<?php

// helpers/firebase.php

// Firebase service account location
define(
    'FIREBASE_CREDENTIALS',
    __DIR__ . '/../private/firebase-service-account.json'
);

// Cache file for OAuth access token.
// Keep this outside the public web directory.
define(
    'FIREBASE_TOKEN_CACHE',
    __DIR__ . '/../private/firebase-token-cache.json'
);


// -----------------------------------------
// 1. BASE64 URL ENCODING
// -----------------------------------------

function base64UrlEncode($data)
{
    return rtrim(
        strtr(base64_encode($data), '+/', '-_'),
        '='
    );
}


// -----------------------------------------
// 2. GENERATE FIREBASE ACCESS TOKEN
// -----------------------------------------

function getFirebaseAccessToken()
{
    if (!file_exists(FIREBASE_CREDENTIALS)) {
        throw new Exception(
            'Firebase credentials file not found.'
        );
    }

    $credentials = json_decode(
        file_get_contents(FIREBASE_CREDENTIALS),
        true
    );

    if (
        empty($credentials['private_key']) ||
        empty($credentials['client_email']) ||
        empty($credentials['project_id'])
    ) {
        throw new Exception(
            'Invalid Firebase service account credentials.'
        );
    }

    // Check cached access token.
    if (file_exists(FIREBASE_TOKEN_CACHE)) {

        $cached = json_decode(
            file_get_contents(FIREBASE_TOKEN_CACHE),
            true
        );

        if (
            !empty($cached['access_token']) &&
            !empty($cached['expires_at']) &&
            $cached['expires_at'] > time() + 60
        ) {
            return $cached['access_token'];
        }
    }

    $now = time();

    // JWT header
    $header = [
        'alg' => 'RS256',
        'typ' => 'JWT'
    ];

    // JWT claims
    $claims = [
        'iss' => $credentials['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => $credentials['token_uri']
            ?? 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600
    ];

    $jwtHeader = base64UrlEncode(
        json_encode($header)
    );

    $jwtClaims = base64UrlEncode(
        json_encode($claims)
    );

    $unsignedJwt = $jwtHeader . '.' . $jwtClaims;

    // Sign JWT using Firebase private key.
    $privateKey = openssl_pkey_get_private(
        $credentials['private_key']
    );

    if (!$privateKey) {
        throw new Exception(
            'Unable to load Firebase private key.'
        );
    }

    $signature = '';

    $signed = openssl_sign(
        $unsignedJwt,
        $signature,
        $privateKey,
        OPENSSL_ALGO_SHA256
    );

    openssl_free_key($privateKey);

    if (!$signed) {
        throw new Exception(
            'Unable to sign Firebase JWT.'
        );
    }

    $jwt = $unsignedJwt . '.' .
        base64UrlEncode($signature);

    // Exchange JWT for OAuth access token.
    $ch = curl_init(
        $credentials['token_uri']
            ?? 'https://oauth2.googleapis.com/token'
    );

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' =>
                'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt
        ]),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/x-www-form-urlencoded'
        ],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);

        throw new Exception(
            'Firebase OAuth cURL error: ' . $error
        );
    }

    $httpCode = curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );

    curl_close($ch);

    $result = json_decode($response, true);

    if (
        $httpCode !== 200 ||
        empty($result['access_token'])
    ) {
        throw new Exception(
            'Firebase OAuth failed: ' . $response
        );
    }

    $accessToken = $result['access_token'];

    // Cache access token until shortly before expiry.
    $cache = [
        'access_token' => $accessToken,
        'expires_at' => time() +
            (int)($result['expires_in'] ?? 3600)
    ];

    file_put_contents(
        FIREBASE_TOKEN_CACHE,
        json_encode($cache),
        LOCK_EX
    );

    @chmod(FIREBASE_TOKEN_CACHE, 0600);

    return $accessToken;
}


// -----------------------------------------
// 3. SEND PUSH NOTIFICATION
// -----------------------------------------

function sendFirebasePush(
    $fcmToken,
    $title,
    $body,
    $data = []
) {
    $credentials = json_decode(
        file_get_contents(FIREBASE_CREDENTIALS),
        true
    );

    $accessToken = getFirebaseAccessToken();

    $projectId = $credentials['project_id'];

    $url =
        "https://fcm.googleapis.com/v1/projects/" .
        $projectId .
        "/messages:send";

    // FCM data values must be strings.
    $data = array_map(
        function ($value) {
            return is_string($value)
                ? $value
                : (string)$value;
        },
        $data
    );

    $payload = [
        'message' => [
            'token' => $fcmToken,

            'notification' => [
                'title' => $title,
                'body' => $body
            ],

            'data' => $data,

            'android' => [
                'priority' => 'high',
                'notification' => [
                    'channel_id' => 'qless_notifications'
                ]
            ]
        ]
    ];

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);

        throw new Exception(
            'FCM cURL error: ' . $error
        );
    }

    $httpCode = curl_getinfo(
        $ch,
        CURLINFO_HTTP_CODE
    );

    curl_close($ch);

    $result = json_decode($response, true);

    if ($httpCode < 200 || $httpCode >= 300) {

        error_log(
            'FCM sending failed: ' . $response
        );

        return [
            'success' => false,
            'http_code' => $httpCode,
            'response' => $result
        ];
    }

    return [
        'success' => true,
        'response' => $result
    ];
}


// -----------------------------------------
// 4. SEND TO ALL USER DEVICES
// -----------------------------------------

function sendFirebaseNotification(
    $pdo,
    $userId,
    $title,
    $message,
    $data = []
) {
    $stmt = $pdo->prepare(
        "SELECT id, fcm_token
         FROM device_tokens
         WHERE user_id = ?"
    );

    $stmt->execute([$userId]);

    $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($devices as $device) {

        try {

            $result = sendFirebasePush(
                $device['fcm_token'],
                $title,
                $message,
                $data
            );

            // Remove permanently invalid/unregistered tokens.
            $error = $result['response']['error'] ?? [];

            $errorCode = $error['details'][0]['errorCode'] ?? '';

            if (
                !$result['success'] &&
                (
                    $errorCode === 'UNREGISTERED' ||
                    ($error['status'] ?? '') === 'NOT_FOUND'
                )
            ) {
                $delete = $pdo->prepare(
                    "DELETE FROM device_tokens WHERE id = ?"
                );

                $delete->execute([$device['id']]);
            }

        } catch (Throwable $e) {

            error_log(
                'Firebase notification error: ' .
                $e->getMessage()
            );
        }
    }
}
