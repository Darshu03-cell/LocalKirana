<?php

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/accounts.php';

/**
 * Validate a Firebase ID token with Google's official Identity Toolkit API.
 * The token and response are never written to logs or returned to the browser.
 */
function firebase_verified_phone_identity(string $idToken): array {
  $config = firebase_phone_auth_config();
  if (!$config) {
    throw new RuntimeException('Phone sign-in is not configured yet. Please try again later.');
  }
  if ($idToken === '' || strlen($idToken) > 12000) {
    throw new RuntimeException('Phone verification could not be completed. Please request a new code and try again.');
  }

  $url = 'https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode($config['apiKey']);
  $payload = json_encode(['idToken' => $idToken]);
  if (!is_string($payload)) {
    throw new RuntimeException('Phone verification is temporarily unavailable. Please try again.');
  }

  $response = false;
  $status = 0;
  if (function_exists('curl_init')) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_POST => true,
      CURLOPT_POSTFIELDS => $payload,
      CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
      CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_TIMEOUT => 12,
      CURLOPT_SSL_VERIFYPEER => true,
      CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
  } elseif (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
    $context = stream_context_create([
      'http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $payload,
        'timeout' => 12,
        'ignore_errors' => true,
      ],
      'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $response = @file_get_contents($url, false, $context);
    foreach ($http_response_header ?? [] as $header) {
      if (preg_match('/^HTTP\/\S+\s+([0-9]{3})/', $header, $match)) $status = (int) $match[1];
    }
  }

  $data = is_string($response) ? json_decode($response, true) : null;
  if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['users'][0])) {
    throw new RuntimeException('Phone verification failed. Check the code and try again.');
  }

  $identity = $data['users'][0];
  $uid = (string) ($identity['localId'] ?? '');
  $phone = (string) ($identity['phoneNumber'] ?? '');
  if ($uid === '' || !preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
    throw new RuntimeException('Firebase did not return a verified phone identity. Please try again.');
  }
  return ['uid' => $uid, 'phone' => $phone];
}
