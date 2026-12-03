<?php

const SIGNUP_OTP_TTL = 600;
const SIGNUP_OTP_RESEND_DELAY = 60;
const SIGNUP_OTP_MAX_ATTEMPTS = 5;

/** Issue and email a one-time signup code. */
function signup_otp_issue(string $email): array {
  $now = time();
  $existing = db_row("SELECT last_sent_at FROM signup_email_otps WHERE email = :email", [':email' => $email]);
  if ($existing && (int) $existing['last_sent_at'] > $now - SIGNUP_OTP_RESEND_DELAY) {
    return ['status' => 'cooldown', 'retry_after' => SIGNUP_OTP_RESEND_DELAY - ($now - (int) $existing['last_sent_at'])];
  }

  $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
  $codeHash = password_hash($code, PASSWORD_DEFAULT);
  db_exec("INSERT INTO signup_email_otps (email, code_hash, expires_at, last_sent_at, attempts)
           VALUES (:email, :hash, :expires, :sent, 0)
           ON CONFLICT(email) DO UPDATE SET code_hash = :hash, expires_at = :expires,
             last_sent_at = :sent, attempts = 0", [
    ':email' => $email,
    ':hash' => $codeHash,
    ':expires' => $now + SIGNUP_OTP_TTL,
    ':sent' => $now,
  ]);

  if (!signup_otp_send_email($email, $code)) {
    db_exec("DELETE FROM signup_email_otps WHERE email = :email AND code_hash = :hash", [
      ':email' => $email,
      ':hash' => $codeHash,
    ]);
    return ['status' => 'mail_failed'];
  }

  return ['status' => 'sent'];
}

/** Check a submitted code and consume it on success. */
function signup_otp_verify(string $email, string $code): string {
  $challenge = db_row("SELECT code_hash, expires_at, attempts FROM signup_email_otps WHERE email = :email", [
    ':email' => $email,
  ]);
  if (!$challenge) return 'missing';
  if ((int) $challenge['expires_at'] <= time()) {
    db_exec("DELETE FROM signup_email_otps WHERE email = :email", [':email' => $email]);
    return 'expired';
  }
  if ((int) $challenge['attempts'] >= SIGNUP_OTP_MAX_ATTEMPTS) return 'locked';

  if (!preg_match('/^[0-9]{6}$/', $code) || !password_verify($code, $challenge['code_hash'])) {
    db_exec("UPDATE signup_email_otps SET attempts = attempts + 1
             WHERE email = :email AND code_hash = :hash", [
      ':email' => $email,
      ':hash' => $challenge['code_hash'],
    ]);
    return (int) $challenge['attempts'] + 1 >= SIGNUP_OTP_MAX_ATTEMPTS ? 'locked' : 'invalid';
  }

  db_exec("DELETE FROM signup_email_otps WHERE email = :email AND code_hash = :hash", [
    ':email' => $email,
    ':hash' => $challenge['code_hash'],
  ]);
  return 'verified';
}

function signup_otp_send_email(string $email, string $code): bool {
  if (!function_exists('mail')) {
    error_log('Signup OTP email could not be sent: PHP mail() is unavailable.');
    return false;
  }

  $from = config_value('signup_otp_from_email', 'SIGNUP_OTP_FROM_EMAIL');
  if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
    error_log('Signup OTP email could not be sent: configure SIGNUP_OTP_FROM_EMAIL.');
    return false;
  }

  $subject = 'Verify your Local Kirana Connect account';
  $body = "Your Local Kirana Connect verification code is: {$code}\n\n"
    . "This code expires in 10 minutes. If you did not request this, you can ignore this email.";
  $headers = [
    'From: Local Kirana Connect <' . $from . '>',
    'Reply-To: ' . $from,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
  ];

  if (!mail($email, $subject, $body, implode("\r\n", $headers))) {
    error_log('Signup OTP email could not be queued by PHP mail().');
    return false;
  }
  return true;
}
