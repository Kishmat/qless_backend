
<?php

// test.php

require_once __DIR__ . '/helpers/firebase.php';

// -----------------------------------------
// CONFIGURATION
// -----------------------------------------

// Replace this with the actual FCM token
// from your Android device.
$fcmToken = 'fto9ioSGQ46AVMPd3-gS0n:APA91bGiHcpWQaqkayCb764lZtR4w0zY_fFVW3qBnnu0ujQGR6R9mG3pZ_SGXp871wJDEGviN4mFmoXl-ct1VVXtWsVzE2nOvFgFUIa2Y7Ycfhu-EmKNQaw';

$title = 'Q-Less Test Notification';

$message = 'Congratulations! Firebase push notifications are working.';

// Optional notification data
$data = [
    'type' => 'test',
    'screen' => 'home',
    'message' => 'Firebase notification test successful'
];


// -----------------------------------------
// SEND TEST NOTIFICATION
// -----------------------------------------

try {

    $result = sendFirebasePush(
        $fcmToken,
        $title,
        $message,
        $data
    );

    header('Content-Type: application/json');

    if ($result['success']) {

        echo json_encode([
            'success' => true,
            'message' => 'Test notification sent successfully!',
            'firebase_response' => $result['response']
        ], JSON_PRETTY_PRINT);

    } else {

        http_response_code(500);

        echo json_encode([
            'success' => false,
            'message' => 'Firebase failed to send notification.',
            'http_code' => $result['http_code'],
            'firebase_response' => $result['response']
        ], JSON_PRETTY_PRINT);
    }

} catch (Throwable $e) {

    http_response_code(500);

    error_log('Firebase test error: ' . $e->getMessage());

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ], JSON_PRETTY_PRINT);
}
