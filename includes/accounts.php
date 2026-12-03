<?php
// Account registry, stored in the SQLite `accounts` table. Passwords are hashed.

require_once __DIR__ . '/db.php';

/** All registered accounts (who can log in). */
function accounts_all(): array {
  return db_all("SELECT * FROM accounts ORDER BY created_at, email");
}

/** Find an account by email (case-insensitive), or null. */
function account_find(string $email): ?array {
  $email = trim($email);
  if ($email === '') return null;
  return db_row("SELECT * FROM accounts WHERE lower(email) = lower(:e)", [':e' => $email]);
}

/** Insert or replace an account (matched by email). */
function account_save(array $account): void {
  $email = strtolower(trim($account['email'] ?? ''));
  if ($email === '') return;
  db_exec("INSERT INTO accounts (email, role, name, shopName, phone, vendorId, password_hash, created_at, address, city, pincode)
           VALUES (:email, :role, :name, :shopName, :phone, :vendorId, :ph, :ca, :address, :city, :pincode)
           ON CONFLICT(email) DO UPDATE SET
             role = :role, name = :name, shopName = :shopName, phone = :phone,
             vendorId = :vendorId, password_hash = :ph", [
    ':email'    => $email,
    ':role'     => $account['role'] ?? 'customer',
    ':name'     => $account['name'] ?? '',
    ':shopName' => $account['shopName'] ?? null,
    ':phone'    => $account['phone'] ?? '',
    ':vendorId' => $account['vendorId'] ?? null,
    ':ph'       => $account['password_hash'] ?? '',
    ':ca'       => date('c'),
    ':address'  => $account['address'] ?? '',
    ':city'     => $account['city'] ?? '',
    ':pincode'  => $account['pincode'] ?? '',
  ]);
}

/** Insert a new account without replacing an existing account with the same email. */
function account_create(array $account): void {
  $email = strtolower(trim($account['email'] ?? ''));
  if ($email === '') throw new InvalidArgumentException('Account email is required.');
  db_exec("INSERT INTO accounts (email, role, name, shopName, phone, vendorId, password_hash, created_at, address, city, pincode)
           VALUES (:email, :role, :name, :shopName, :phone, :vendorId, :ph, :ca, :address, :city, :pincode)", [
    ':email'    => $email,
    ':role'     => $account['role'] ?? 'customer',
    ':name'     => $account['name'] ?? '',
    ':shopName' => $account['shopName'] ?? null,
    ':phone'    => $account['phone'] ?? '',
    ':vendorId' => $account['vendorId'] ?? null,
    ':ph'       => $account['password_hash'] ?? '',
    ':ca'       => date('c'),
    ':address'  => $account['address'] ?? '',
    ':city'     => $account['city'] ?? '',
    ':pincode'  => $account['pincode'] ?? '',
  ]);
}

/** Update just the editable profile fields for an account (no password change). */
function account_update_profile(string $email, array $f): void {
  db_exec("UPDATE accounts SET name = :name, phone = :phone, address = :address, city = :city, pincode = :pincode
           WHERE lower(email) = lower(:e)", [
    ':name'    => $f['name'] ?? '',
    ':phone'   => $f['phone'] ?? '',
    ':address' => $f['address'] ?? '',
    ':city'    => $f['city'] ?? '',
    ':pincode' => $f['pincode'] ?? '',
    ':e'       => trim($email),
  ]);
}

/** True once the customer has entered a delivery address. */
function profile_complete(array $user): bool {
  return trim($user['address'] ?? '') !== '';
}

/** Register/replace an account, hashing the plaintext password. */
function account_register(array $fields, string $password): void {
  $fields['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
  unset($fields['password']);
  account_save($fields);
}

/** Remove an account by email (revoke login). */
function account_delete(string $email): void {
  db_exec("DELETE FROM accounts WHERE lower(email) = lower(:e)", [':e' => trim($email)]);
}

/** Verify credentials. Returns the account on success, null otherwise. */
function account_authenticate(string $email, string $password): ?array {
  $a = account_find($email);
  if ($a && password_verify($password, $a['password_hash'] ?? '')) return $a;
  return null;
}

/** Convert a stored account into the session "user" shape used across the app. */
function account_to_user(array $a): array {
  $phoneAuth = !empty($a['firebase_uid']);
  $user = [
    'id'      => $a['vendorId'] ?? 1,
    'name'    => $a['name']  ?? 'User',
    'email'   => $a['email'] ?? '',
    'contact_email' => $phoneAuth ? '' : ($a['email'] ?? ''),
    'phone_auth' => $phoneAuth,
    'role'    => $a['role']  ?? 'customer',
    'phone'   => $a['phone'] ?? '',
    'address' => $a['address'] ?? '',
    'city'    => $a['city'] ?? '',
    'pincode' => $a['pincode'] ?? '',
  ];
  if (($a['role'] ?? '') === 'vendor') {
    $user['shopName'] = $a['shopName'] ?? '';
  }
  return $user;
}

/** A contact label for interfaces; internal Firebase relation keys are never shown as email. */
function account_contact_label(array $account): string {
  if (!empty($account['firebase_uid'])) {
    $phone = trim((string) ($account['phone'] ?? ''));
    return $phone !== '' ? 'Phone · ' . $phone : 'Phone sign-in';
  }
  return trim((string) ($account['email'] ?? ''));
}

/** Hide internal relation keys even when their account row has since been deleted. */
function account_contact_email_from_key(string $key): string {
  return str_starts_with($key, 'phoneauth:') ? '' : $key;
}

/**
 * Create or restore a customer account after Firebase has verified this UID and
 * E.164 phone number through its official Identity Toolkit lookup endpoint.
 * Legacy customer phone values are deliberately not linked: they were not
 * verified and may be ambiguous.
 */
function account_firebase_customer_login(string $uid, string $phone, string $name): array {
  if ($uid === '' || !preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {
    throw new InvalidArgumentException('Firebase did not return a valid verified phone identity.');
  }

  $pdo = db();
  $pdo->beginTransaction();
  try {
    $account = db_row("SELECT * FROM accounts WHERE firebase_uid = :uid LIMIT 1", [':uid' => $uid]);
    if ($account) {
      if (($account['role'] ?? '') !== 'customer' || ($account['phone'] ?? '') !== $phone) {
        throw new RuntimeException('This verified phone identity has changed. Please contact support to review your account.');
      }
      $pdo->commit();
      return ['account' => $account, 'created' => false];
    }

    $candidate = preg_replace('/[^0-9+]/', '', $phone);
    $legacyCustomers = db_all("SELECT phone FROM accounts WHERE role = 'customer' AND firebase_uid IS NULL AND COALESCE(phone, '') <> ''");
    foreach ($legacyCustomers as $legacy) {
      if (preg_replace('/[^0-9+]/', '', (string) $legacy['phone']) === $candidate) {
        throw new RuntimeException('One or more existing customer accounts use this phone, but the saved number was not verified. No account was linked. Please contact support to verify ownership and resolve any duplicate records before migration.');
      }
    }

    $identityKey = 'phoneauth:' . hash('sha256', $uid);
    if (account_find($identityKey)) {
      throw new RuntimeException('We could not safely create this customer account. Please contact support.');
    }
    $displayName = trim($name);
    if ($displayName === '') $displayName = 'Customer';
    $displayName = mb_substr($displayName, 0, 80);
    db_exec("INSERT INTO accounts
      (email, role, name, phone, password_hash, created_at, firebase_uid, phone_verified_at)
      VALUES (:key, 'customer', :name, :phone, '', :created, :uid, :verified)", [
        ':key' => $identityKey,
        ':name' => $displayName,
        ':phone' => $phone,
        ':created' => date('c'),
        ':uid' => $uid,
        ':verified' => date('c'),
      ]);
    $account = db_row("SELECT * FROM accounts WHERE firebase_uid = :uid LIMIT 1", [':uid' => $uid]);
    $pdo->commit();
    return ['account' => $account, 'created' => true];
  } catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($error instanceof PDOException && str_contains(strtolower($error->getMessage()), 'unique')) {
      throw new RuntimeException('This phone identity is already connected to an account. Please sign in with that verified number or contact support.', 0, $error);
    }
    throw $error;
  }
}
