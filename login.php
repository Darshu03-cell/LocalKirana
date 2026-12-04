<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/signup_otp.php';
require_once __DIR__ . '/includes/firebase_phone_auth.php';

$roleInfo = [
  'customer' => ['icon' => 'user',    'title' => 'Customer',         'desc' => 'Order groceries from local stores'],
  'vendor'   => ['icon' => 'store',   'title' => 'Vendor',           'desc' => 'Manage your kirana store'],
  'supplier' => ['icon' => 'package', 'title' => 'Supplier',         'desc' => 'Supply products to vendors'],
  'delivery' => ['icon' => 'truck',   'title' => 'Delivery Partner', 'desc' => 'Manage your deliveries'],
  'admin'    => ['icon' => 'shield',  'title' => 'Admin',            'desc' => 'System administration'],
  'superadmin' => ['icon' => 'shield-check', 'title' => 'Super Admin', 'desc' => 'Monitor orders, payments & customers'],
];
$loginRoles = ['customer', 'vendor', 'supplier', 'delivery'];

$activeRole = $_GET['role'] ?? 'customer';
if (!isset($roleInfo[$activeRole])) $activeRole = 'customer';
$mode = ($_GET['mode'] ?? 'signin') === 'signup' ? 'signup' : 'signin';
$phoneAuthConfig = firebase_phone_auth_config();

/** Admin / Super Admin accounts can't be self-created once one exists — otherwise
 *  anyone could sign up as an admin. The very first one may still register. */
function signup_allowed(string $role): bool {
  if (!in_array($role, ['admin', 'superadmin'], true)) return true;
  return !db_row("SELECT 1 FROM accounts WHERE role = :r LIMIT 1", [':r' => $role]);
}
if ($mode === 'signup' && !signup_allowed($activeRole)) $mode = 'signin';
$isSignup = $mode === 'signup';
$pendingSignup = $_SESSION['pending_signup'] ?? null;
$showOtpVerification = $isSignup && is_array($pendingSignup)
  && ($pendingSignup['role'] ?? '') === $activeRole;
if (empty($_SESSION['signup_csrf_token'])) {
  $_SESSION['signup_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $role     = $_POST['role'] ?? 'customer';
  $email    = strtolower(trim($_POST['email'] ?? ''));
  $password = (string) ($_POST['password'] ?? '');
  $back     = 'login.php?role=' . urlencode($role) . '&mode=' . (!empty($_POST['signup']) ? 'signup' : 'signin');

  if (!isset($roleInfo[$role])) { header('Location: login.php'); exit; }

  if ($role === 'customer') {
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (int $status, array $payload): void {
      http_response_code($status);
      echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
      exit;
    };
    if (($_POST['action'] ?? '') !== 'firebase_customer_login') {
      $respond(400, ['ok' => false, 'message' => 'Customer accounts sign in with verified phone OTP only.']);
    }
    if (!hash_equals($_SESSION['signup_csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
      $respond(403, ['ok' => false, 'message' => 'Your session expired. Refresh this page and try again.']);
    }
    if (!$phoneAuthConfig) {
      $respond(503, ['ok' => false, 'message' => 'Phone sign-in is not configured yet. Please try again later.']);
    }
    try {
      $identity = firebase_verified_phone_identity((string) ($_POST['id_token'] ?? ''));
      $result = account_firebase_customer_login(
        $identity['uid'],
        $identity['phone'],
        trim((string) ($_POST['name'] ?? ''))
      );
      session_regenerate_id(true);
      $_SESSION['user'] = account_to_user($result['account']);
      $_SESSION['show_location_choice'] = (bool) $result['created'];
      $respond(200, ['ok' => true, 'redirect' => 'index.php']);
    } catch (Throwable $error) {
      $message = !($error instanceof PDOException) && ($error instanceof RuntimeException || $error instanceof InvalidArgumentException)
        ? $error->getMessage()
        : 'Phone sign-in could not be completed. Please try again or contact support.';
      $respond(401, ['ok' => false, 'message' => $message]);
    }
  }

  /* ------------------------------- SIGN UP ------------------------------- */
  if (!empty($_POST['signup'])) {
    if (!hash_equals($_SESSION['signup_csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
      set_flash('Your form expired. Please try again.', 'error');
      header('Location: ' . $back); exit;
    }
    if (!signup_allowed($role)) {
      set_flash(ucfirst($role) . ' accounts can only be created by the existing administrator.', 'error');
      header('Location: login.php?role=' . urlencode($role) . '&mode=signin'); exit;
    }
    if (!in_array($role, ['customer', 'vendor', 'supplier', 'delivery'], true)) {
      $name = trim($_POST['name'] ?? '');
      if ($email === '' || $password === '' || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        set_flash('Please enter a valid email address, your name and a password.', 'error');
        header('Location: ' . $back); exit;
      }
      if (account_find($email)) {
        set_flash('An account with ' . $email . ' already exists. Please sign in.', 'error');
        header('Location: login.php?role=' . urlencode($role) . '&mode=signin'); exit;
      }
      account_register([
        'email' => $email,
        'role' => $role,
        'name' => $name,
        'phone' => trim($_POST['phone'] ?? ''),
      ], $password);
      session_regenerate_id(true);
      $_SESSION['user'] = account_to_user(account_find($email));
      set_flash('Account created — welcome, ' . $name . '!');
      header('Location: ' . dashboard_for($role));
      exit;
    }
    $signupAction = $_POST['signup_action'] ?? '';

    if ($signupAction === 'request') {
      $name = trim($_POST['name'] ?? '');
      if ($email === '' || $password === '' || $name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        set_flash('Please enter a valid email address, your name and a password.', 'error');
        header('Location: ' . $back); exit;
      }
      if (account_find($email)) {
        set_flash('An account with ' . $email . ' already exists. Please sign in.', 'error');
        header('Location: login.php?role=' . urlencode($role) . '&mode=signin'); exit;
      }

      $result = signup_otp_issue($email);
      if ($result['status'] === 'cooldown') {
        set_flash('Please wait ' . max(1, (int) $result['retry_after']) . ' seconds before requesting another code.', 'error');
        header('Location: ' . $back); exit;
      }
      if ($result['status'] !== 'sent') {
        set_flash('We could not send a verification email. Please try again later or contact support.', 'error');
        header('Location: ' . $back); exit;
      }

      $_SESSION['pending_signup'] = [
        'email' => $email,
        'role' => $role,
        'name' => $name,
        'phone' => trim($_POST['phone'] ?? ''),
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'shopName' => trim($_POST['shopName'] ?? ''),
        'company' => trim($_POST['company'] ?? ''),
        'vehicle' => trim($_POST['vehicle'] ?? 'Bike'),
      ];
      set_flash('We sent a six-digit verification code to ' . $email . '.', 'success');
      header('Location: ' . $back); exit;
    }

    if ($signupAction === 'cancel') {
      $pending = $_SESSION['pending_signup'] ?? null;
      if (is_array($pending) && ($pending['role'] ?? '') === $role) {
        db_exec("DELETE FROM signup_email_otps WHERE email = :email", [':email' => $pending['email']]);
        unset($_SESSION['pending_signup']);
      }
      header('Location: ' . $back); exit;
    }

    $pending = $_SESSION['pending_signup'] ?? null;
    if (!is_array($pending) || ($pending['role'] ?? '') !== $role) {
      set_flash('Please start sign-up again to request an email verification code.', 'error');
      header('Location: ' . $back); exit;
    }

    if ($signupAction === 'resend') {
      $result = signup_otp_issue($pending['email']);
      if ($result['status'] === 'sent') {
        set_flash('A new verification code was sent to ' . $pending['email'] . '.');
      } elseif ($result['status'] === 'cooldown') {
        set_flash('Please wait ' . max(1, (int) $result['retry_after']) . ' seconds before requesting another code.', 'error');
      } else {
        set_flash('We could not send a verification email. Please try again later or contact support.', 'error');
      }
      header('Location: ' . $back); exit;
    }

    if ($signupAction !== 'verify') {
      set_flash('Please verify your email address to finish sign-up.', 'error');
      header('Location: ' . $back); exit;
    }

    $verification = signup_otp_verify($pending['email'], trim($_POST['otp'] ?? ''));
    if ($verification !== 'verified') {
      $messages = [
        'missing' => 'No active verification code was found. Request a new code.',
        'expired' => 'That verification code expired. Request a new code.',
        'locked' => 'Too many incorrect attempts. Request a new code to try again.',
        'invalid' => 'That verification code is incorrect. Please try again.',
      ];
      set_flash($messages[$verification] ?? 'Email verification failed. Please request a new code.', 'error');
      header('Location: ' . $back); exit;
    }

    if (account_find($pending['email'])) {
      unset($_SESSION['pending_signup']);
      set_flash('An account with ' . $pending['email'] . ' already exists. Please sign in.', 'error');
      header('Location: login.php?role=' . urlencode($role) . '&mode=signin'); exit;
    }

    $name = $pending['name'];
    $phone = $pending['phone'];
    $account = [
      'email' => $pending['email'],
      'role' => $role,
      'name' => $name,
      'phone' => $phone,
      'password_hash' => $pending['password_hash'],
    ];
    $pdo = db();
    $pdo->beginTransaction();
    try {
      if ($role === 'vendor') {
        $profile = vendor_profile_create([
          'name' => $pending['shopName'] ?: ($name . "'s Store"),
          'owner' => $name,
          'email' => $pending['email'],
          'phone' => $phone,
        ]);
        $account['shopName'] = $profile['name'];
        $account['vendorId'] = $profile['id'];
      } elseif ($role === 'supplier') {
        supplier_profile_create([
          'name' => $pending['company'] ?: $name,
          'contact' => $name,
          'email' => $pending['email'],
          'phone' => $phone,
        ]);
      } elseif ($role === 'delivery') {
        delivery_profile_create([
          'name' => $name,
          'email' => $pending['email'],
          'phone' => $phone,
          'vehicle' => $pending['vehicle'] ?: 'Bike',
        ]);
      }

      account_create($account);
      $pdo->commit();
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      throw $error;
    }
    unset($_SESSION['pending_signup']);
    session_regenerate_id(true);
    $_SESSION['user'] = account_to_user(account_find($pending['email']));
    if ($role === 'customer') {
      set_flash('Welcome, ' . $name . '! Please add your delivery address to finish your profile.');
      header('Location: profile.php');
    } elseif ($role === 'delivery') {
      set_flash('Welcome, ' . $name . '! Complete your profile and upload an ID proof — you can take orders once it is verified.');
      header('Location: delivery.php?tab=profile');
    } else {
      set_flash('Account created — welcome, ' . $name . '!');
      header('Location: ' . dashboard_for($role));
    }
    exit;
  }

  /* ------------------------------- SIGN IN ------------------------------- */
  $acct = account_authenticate($email, $password);
  if (!$acct) {
    set_flash('Invalid email or password. If you are new, please sign up.', 'error');
    header('Location: ' . $back); exit;
  }
  // Each login page is for one role only — a vendor account can't sign in on the
  // Customer page (and so on). Point them to the page for the role they registered as.
  $acctRole = $acct['role'] ?? 'customer';
  if ($acctRole !== $role) {
    $right = $roleInfo[$acctRole]['title'] ?? ucfirst($acctRole);
    set_flash('This account is registered as a ' . $right . '. Please sign in on the ' . $right . ' login.', 'error');
    header('Location: login.php?role=' . urlencode($acctRole) . '&mode=signin'); exit;
  }
  session_regenerate_id(true);
  $_SESSION['user'] = account_to_user($acct);
  if (($acct['role'] ?? '') === 'customer' && !profile_complete($_SESSION['user'])) {
    set_flash('Welcome back! Please add your delivery address to place orders.');
    header('Location: profile.php');
  } else {
    set_flash('Signed in as ' . $_SESSION['user']['name'] . '.');
    header('Location: ' . dashboard_for($acct['role']));
  }
  exit;
}

$page_title = $activeRole === 'customer'
  ? 'Phone sign-in · Local Kirana Connect'
  : (($isSignup ? 'Sign Up' : 'Login') . ' · Local Kirana Connect');
require __DIR__ . '/partials/head.php';
?>
<?php if ($activeRole === 'customer'): ?>
<style>#kirana-chat { display: none; }</style>
<?php endif; ?>
<div class="min-h-screen bg-[#f7f6ef] flex items-center justify-center p-3 sm:p-6">
  <div class="bg-white rounded-2xl shadow-xl w-full <?= $activeRole === 'customer' ? 'max-w-md border border-stone-200' : 'max-w-5xl' ?> overflow-hidden">
    <div class="<?= $activeRole === 'customer' ? '' : 'grid grid-cols-1 md:grid-cols-2' ?>">
      <?php if ($activeRole !== 'customer'): ?>
      <!-- Left branding -->
      <div class="bg-gradient-to-br from-green-600 to-green-500 px-5 py-4 md:p-12 text-white flex flex-col justify-center">
        <div class="mb-1 md:mb-8">
          <i data-lucide="shopping-cart" class="w-9 h-9 md:w-16 md:h-16 mb-1 md:mb-4"></i>
          <h1 class="text-2xl md:text-4xl font-bold mb-1 md:mb-4"><?= e(brand_name()) ?></h1>
          <p class="text-green-50 text-sm md:text-lg">Empowering local businesses with digital solutions</p>
        </div>
        <div class="hidden md:block space-y-4">
          <?php foreach ([['user', 'For Customers', 'Order from nearby stores, delivered fast'], ['store', 'For Vendors', 'Grow your business online'], ['package', 'For Suppliers', 'Connect with multiple vendors']] as $perk): ?>
            <div class="flex items-start gap-3">
              <div class="bg-white/20 rounded-lg p-2"><i data-lucide="<?= $perk[0] ?>" class="w-6 h-6"></i></div>
              <div><h3 class="font-semibold mb-1"><?= e($perk[1]) ?></h3><p class="text-sm text-green-50"><?= e($perk[2]) ?></p></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <!-- Right form -->
      <div class="<?= $activeRole === 'customer' ? 'p-5 sm:p-8' : 'p-8 md:p-12' ?>">
        <?php if ($activeRole === 'customer'): ?>
          <div class="mb-6 flex items-center justify-between gap-3">
            <a href="index.php" class="flex min-w-0 items-center gap-2 text-sm font-bold text-stone-900">
              <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-emerald-800 text-white"><i data-lucide="shopping-basket" class="h-5 w-5"></i></span>
              <span class="truncate"><?= e(brand_name()) ?></span>
            </a>
            <a href="index.php" class="shrink-0 rounded-lg px-3 py-2 text-sm font-semibold text-stone-600 hover:bg-stone-100">Back to shop</a>
          </div>
        <?php else: ?>
          <a href="index.php" class="inline-block mb-6 px-4 py-2 rounded-lg text-gray-700 hover:bg-gray-100">← Back to Home</a>
        <?php endif; ?>

        <?php if ($activeRole !== 'customer'): ?>
        <div class="grid grid-cols-4 gap-1 mb-6 bg-gray-100 rounded-lg p-1">
          <?php foreach ($loginRoles as $role): $info = $roleInfo[$role]; ?>
            <a href="login.php?role=<?= $role ?>&mode=<?= $mode ?>" title="<?= e($info['title']) ?>"
               class="flex flex-col items-center justify-center gap-0.5 py-2 rounded-md <?= $activeRole === $role ? 'bg-white shadow text-green-600' : 'text-gray-500 hover:text-gray-700' ?>">
              <i data-lucide="<?= $info['icon'] ?>" class="w-4 h-4"></i>
              <span class="text-[10px] leading-tight font-medium text-center"><?= e($role === 'delivery' ? 'Delivery' : $info['title']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php $info = $roleInfo[$activeRole]; ?>
        <div class="text-center <?= $activeRole === 'customer' ? 'mb-5' : 'mb-6' ?>">
          <?php if ($activeRole !== 'customer'): ?><i data-lucide="<?= $info['icon'] ?>" class="w-12 h-12 text-green-600 mx-auto mb-3"></i><?php endif; ?>
          <h2 class="<?= $activeRole === 'customer' ? 'text-2xl sm:text-3xl' : 'text-2xl' ?> font-bold text-gray-900"><?= $activeRole === 'customer' ? 'Sign in or join with your phone' : ($showOtpVerification ? 'Verify your email' : ($isSignup ? 'Create ' . e($info['title']) . ' account' : e($info['title']) . ' Login')) ?></h2>
          <p class="text-gray-600 mt-1"><?= $activeRole === 'customer' ? 'One verified mobile number for your Local Kirana account.' : ($showOtpVerification ? 'Enter the six-digit code sent to ' . e($pendingSignup['email']) : e($info['desc'])) ?></p>
          <?php if ($isSignup && $activeRole !== 'customer' && !$showOtpVerification): ?>
            <p class="mt-2 text-xs font-semibold text-emerald-800">New accounts are verified by email OTP.</p>
          <?php endif; ?>
        </div>

        <?php if ($activeRole === 'customer' || $showOtpVerification): ?>
          <?php if ($activeRole === 'customer'): ?>
            <?php if (!$phoneAuthConfig): ?>
              <div class="rounded-xl border border-amber-300 bg-amber-50 p-4" role="status">
                <p class="font-semibold text-amber-950">Phone sign-in setup required</p>
                <p class="mt-1 text-sm leading-relaxed text-amber-900">Firebase Phone Authentication is not configured for this site yet. Customer sign-in is phone-only; no email/password fallback is available.</p>
              </div>
            <?php endif; ?>
            <section id="customer-phone-auth" class="space-y-4" data-configured="<?= $phoneAuthConfig ? 'true' : 'false' ?>">
              <label class="block text-sm font-medium text-gray-800" for="customer-name">Name <span class="font-normal text-gray-500">(optional)</span></label>
              <input id="customer-name" type="text" maxlength="80" autocomplete="name" placeholder="How should we address you?" class="w-full rounded-lg border border-stone-300 px-3 py-3 outline-none focus:ring-2 focus:ring-emerald-600" <?= $phoneAuthConfig ? '' : 'disabled' ?> />
              <label class="block text-sm font-medium text-gray-800" for="customer-phone">Mobile number</label>
              <input id="customer-phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="+91 98765 43210" aria-describedby="phone-help" class="w-full rounded-lg border border-stone-300 px-3 py-3 outline-none focus:ring-2 focus:ring-emerald-600" <?= $phoneAuthConfig ? 'required' : 'disabled' ?> />
              <p id="phone-help" class="text-xs text-stone-500">Enter the full number with country code. Firebase will verify it with an SMS code.</p>
              <div id="recaptcha-container"></div>
              <input type="hidden" id="phone-auth-csrf" value="<?= e($_SESSION['signup_csrf_token']) ?>" />
              <button id="phone-send-code" type="button" class="w-full rounded-lg bg-emerald-800 px-4 py-3 font-semibold text-white hover:bg-emerald-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800 disabled:cursor-not-allowed disabled:opacity-50" <?= $phoneAuthConfig ? '' : 'disabled' ?>>Send verification code</button>
              <div id="phone-code-step" class="hidden space-y-3">
                <p id="phone-code-destination" class="text-sm text-stone-600" aria-live="polite"></p>
                <label class="block text-sm font-medium text-gray-800" for="customer-code">Six-digit SMS code</label>
                <input id="customer-code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" disabled class="w-full rounded-lg border border-stone-300 px-3 py-3 tracking-[0.3em] outline-none focus:ring-2 focus:ring-emerald-600 disabled:bg-stone-100" />
                <button id="phone-verify-code" type="button" disabled class="w-full rounded-lg bg-emerald-800 px-4 py-3 font-semibold text-white hover:bg-emerald-900 disabled:cursor-not-allowed disabled:opacity-50">Verify and continue</button>
                <button id="phone-resend-code" type="button" aria-live="polite" disabled class="w-full py-2 text-sm font-semibold text-emerald-800 disabled:text-stone-400">Resend code in 30s</button>
                <button id="phone-change-number" type="button" disabled class="w-full py-2 text-sm font-semibold text-emerald-800 hover:underline disabled:text-stone-400">Use a different number</button>
              </div>
              <p id="phone-auth-status" class="min-h-5 text-sm text-stone-600" role="status" aria-live="polite"></p>
            </section>
            <p class="mt-5 text-center text-xs leading-relaxed text-stone-500">By continuing, you agree to Firebase's reCAPTCHA protection. Your number is used to sign in, not as an email or password.</p>
            <?php if ($phoneAuthConfig): ?>
              <script type="application/json" id="firebase-phone-config"><?= json_encode($phoneAuthConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
              <script type="module">
                import { initializeApp } from 'https://www.gstatic.com/firebasejs/10.14.1/firebase-app.js';
                import { getAuth, RecaptchaVerifier, signInWithPhoneNumber, signOut } from 'https://www.gstatic.com/firebasejs/10.14.1/firebase-auth.js';

                const settings = JSON.parse(document.getElementById('firebase-phone-config').textContent);
                const auth = getAuth(initializeApp(settings));
                const phoneInput = document.getElementById('customer-phone');
                const codeInput = document.getElementById('customer-code');
                const nameInput = document.getElementById('customer-name');
                const sendButton = document.getElementById('phone-send-code');
                const verifyButton = document.getElementById('phone-verify-code');
                const resendButton = document.getElementById('phone-resend-code');
                const changeButton = document.getElementById('phone-change-number');
                const codeStep = document.getElementById('phone-code-step');
                const status = document.getElementById('phone-auth-status');
                const csrf = document.getElementById('phone-auth-csrf').value;
                let verifier = null;
                let confirmation = null;
                let resendTimer = null;

                function showError(error) {
                  const code = error && error.code ? error.code : '';
                  const detail = error && typeof error.message === 'string'
                    ? error.message.slice(0, 180)
                    : '';
                  const messages = {
                    'auth/invalid-phone-number': 'Enter a complete phone number with country code.',
                    'auth/too-many-requests': 'Too many attempts. Please wait a while and try again.',
                    'auth/quota-exceeded': 'SMS verification is temporarily unavailable. Please try again later.',
                    'auth/invalid-verification-code': 'That code is incorrect. Check it and try again.',
                    'auth/code-expired': 'That code has expired. Request a new one.',
                    'auth/captcha-check-failed': 'The reCAPTCHA check failed. Refresh the page and try again.',
                    'auth/operation-not-allowed': 'Phone sign-in is not enabled in Firebase Authentication.',
                    'auth/unauthorized-domain': 'This website domain is not authorized in Firebase Authentication.',
                    'auth/invalid-app-credential': 'Firebase could not verify this app. Check the authorized domain and reCAPTCHA settings.',
                    'auth/network-request-failed': 'Network request failed. Check your internet connection and try again.',
                    'auth/invalid-api-key': 'The Firebase API key is invalid. Check the Firebase web app settings.'
                  };
                  status.textContent = messages[code] || (code
                    ? 'Phone verification failed (' + code + '). Please share this error code for help.'
                    : detail
                      ? 'Phone verification failed: ' + detail
                      : 'Phone verification failed for an unknown reason. Refresh the page and try again.');
                  status.className = 'min-h-5 text-sm text-red-700';
                }
                function resetVerifier() {
                  if (resendTimer) clearInterval(resendTimer);
                  resendTimer = null;
                  if (verifier) verifier.clear();
                  verifier = null;
                  confirmation = null;
                  codeStep.classList.add('hidden');
                  sendButton.classList.remove('hidden');
                  codeInput.disabled = true;
                  verifyButton.disabled = true;
                  resendButton.disabled = true;
                  changeButton.disabled = true;
                  resendButton.textContent = 'Resend code in 30s';
                  status.textContent = '';
                  codeInput.value = '';
                }

                function beginResendCountdown() {
                  if (resendTimer) clearInterval(resendTimer);
                  let remaining = 30;
                  resendButton.disabled = true;
                  resendButton.textContent = 'Resend code in ' + remaining + 's';
                  resendTimer = setInterval(() => {
                    remaining -= 1;
                    if (remaining <= 0) {
                      clearInterval(resendTimer);
                      resendTimer = null;
                      resendButton.disabled = false;
                      resendButton.textContent = 'Resend code';
                    } else {
                      resendButton.textContent = 'Resend code in ' + remaining + 's';
                    }
                  }, 1000);
                }

                async function requestCode(isResend) {
                  const phone = phoneInput.value.trim();
                  if (!/^\+[1-9]\d{7,14}$/.test(phone.replace(/[\s()-]/g, ''))) {
                    status.textContent = 'Enter the full phone number including + and country code.';
                    status.className = 'min-h-5 text-sm text-red-700';
                    phoneInput.focus();
                    return;
                  }
                  if (isResend) {
                    beginResendCountdown();
                    if (verifier) verifier.clear();
                    verifier = null;
                  } else {
                    sendButton.disabled = true;
                  }
                  status.textContent = 'Preparing secure verification…';
                  status.className = 'min-h-5 text-sm text-stone-600';
                  try {
                    if (!verifier) verifier = new RecaptchaVerifier(auth, 'recaptcha-container', { size: 'invisible' });
                    confirmation = await signInWithPhoneNumber(auth, phone.replace(/[\s()-]/g, ''), verifier);
                    codeStep.classList.remove('hidden');
                    sendButton.classList.add('hidden');
                    codeInput.disabled = false;
                    verifyButton.disabled = false;
                    changeButton.disabled = false;
                    document.getElementById('phone-code-destination').textContent = 'Enter the code sent to ' + phone;
                    status.textContent = isResend ? 'A new code was sent. Check your SMS messages.' : 'Code sent. Check your SMS messages.';
                    status.className = 'min-h-5 text-sm text-emerald-800';
                    if (!isResend) codeInput.focus();
                    if (!isResend) beginResendCountdown();
                  } catch (error) {
                    showError(error);
                    if (verifier && error && error.code !== 'auth/too-many-requests') {
                      try { verifier.clear(); } catch (_) {}
                      verifier = null;
                    }
                  } finally {
                    if (!isResend) sendButton.disabled = false;
                  }
                }

                sendButton.addEventListener('click', () => requestCode(false));
                resendButton.addEventListener('click', () => requestCode(true));

                verifyButton.addEventListener('click', async () => {
                  if (!confirmation || !/^\d{6}$/.test(codeInput.value.trim())) {
                    status.textContent = 'Enter the six-digit code from your SMS.';
                    status.className = 'min-h-5 text-sm text-red-700';
                    return;
                  }
                  verifyButton.disabled = true;
                  status.textContent = 'Verifying your number…';
                  status.className = 'min-h-5 text-sm text-stone-600';
                  try {
                    const result = await confirmation.confirm(codeInput.value.trim());
                    const token = await result.user.getIdToken(true);
                    const body = new URLSearchParams({
                      role: 'customer',
                      action: 'firebase_customer_login',
                      csrf_token: csrf,
                      id_token: token,
                      name: nameInput.value.trim()
                    });
                    const response = await fetch('login.php', {
                      method: 'POST',
                      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                      body: body.toString(),
                      credentials: 'same-origin'
                    });
                    const outcome = await response.json();
                    await signOut(auth);
                    if (!response.ok || !outcome.ok) throw new Error(outcome.message || 'Phone sign-in failed.');
                    window.location.assign(outcome.redirect || 'index.php');
                  } catch (error) {
                    status.textContent = error.message && !error.code ? error.message : '';
                    if (!status.textContent) showError(error);
                    else status.className = 'min-h-5 text-sm text-red-700';
                  } finally {
                    verifyButton.disabled = false;
                  }
                });
                changeButton.addEventListener('click', resetVerifier);
              </script>
            <?php endif; ?>
          <?php else: ?>
          <form method="post" action="login.php" class="space-y-4">
            <input type="hidden" name="role" value="<?= e($activeRole) ?>" />
            <input type="hidden" name="signup" value="1" />
            <input type="hidden" name="signup_action" value="verify" />
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['signup_csrf_token']) ?>" />
            <div>
              <label class="block text-sm font-medium mb-1" for="otp">Email verification code</label>
              <input id="otp" name="otp" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required class="w-full border rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-green-500" />
            </div>
            <button class="w-full bg-green-600 hover:bg-green-700 text-white py-2.5 rounded-lg font-medium">Verify email and create account</button>
          </form>
          <div class="flex items-center justify-between mt-4 text-sm">
            <form method="post" action="login.php">
              <input type="hidden" name="role" value="<?= e($activeRole) ?>" />
              <input type="hidden" name="signup" value="1" />
              <input type="hidden" name="signup_action" value="resend" />
              <input type="hidden" name="csrf_token" value="<?= e($_SESSION['signup_csrf_token']) ?>" />
              <button class="text-green-600 font-semibold">Resend code</button>
            </form>
            <form method="post" action="login.php">
              <input type="hidden" name="role" value="<?= e($activeRole) ?>" />
              <input type="hidden" name="signup" value="1" />
              <input type="hidden" name="signup_action" value="cancel" />
              <input type="hidden" name="csrf_token" value="<?= e($_SESSION['signup_csrf_token']) ?>" />
              <button class="text-gray-500 hover:text-gray-700">Use a different email</button>
            </form>
          </div>
          <?php endif; ?>
        <?php else: ?>
        <form method="post" action="login.php" class="space-y-4">
          <input type="hidden" name="role" value="<?= e($activeRole) ?>" />
          <?php if ($isSignup): ?>
            <input type="hidden" name="signup" value="1" />
            <input type="hidden" name="signup_action" value="request" />
            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['signup_csrf_token']) ?>" />
            <div>
              <label class="block text-sm font-medium mb-1" for="name"><?= $activeRole === 'supplier' ? 'Contact person' : 'Full name' ?></label>
              <input id="name" name="name" type="text" required placeholder="Enter your name" class="w-full border rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-green-500" />
            </div>
            <?php if ($activeRole === 'vendor'): ?>
              <div><label class="block text-sm font-medium mb-1" for="shopName">Store name</label><input id="shopName" name="shopName" type="text" placeholder="e.g. Sharma Kirana Store" class="w-full border rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-green-500" /></div>
            <?php elseif ($activeRole === 'supplier'): ?>
              <div><label class="block text-sm font-medium mb-1" for="company">Company name</label><input id="company" name="company" type="text" placeholder="e.g. Wholesale Foods India" class="w-full border rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-green-500" /></div>
            <?php elseif ($activeRole === 'delivery'): ?>
              <div><label class="block text-sm font-medium mb-1" for="vehicle">Vehicle</label>
                <select id="vehicle" name="vehicle" class="w-full border rounded-lg px-3 py-2"><option>Bike</option><option>Scooter</option><option>Car</option><option>Van</option></select>
              </div>
            <?php endif; ?>
            <div><label class="block text-sm font-medium mb-1" for="phone">Phone for contact only <span class="text-xs text-gray-400">(optional; not verified)</span></label><input id="phone" name="phone" type="text" placeholder="+91 ..." class="w-full border rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-green-500" /></div>
          <?php endif; ?>
          <div>
            <label class="block text-sm font-medium mb-1" for="email">Email</label>
            <input id="email" name="email" type="email" required placeholder="Enter your email" class="w-full border rounded-lg px-3 py-2 outline-none focus:ring-2 focus:ring-green-500" />
          </div>
          <div>
            <label class="block text-sm font-medium mb-1" for="password">Password</label>
            <div class="relative">
              <input id="password" name="password" type="password" required placeholder="Enter your password" class="w-full border rounded-lg px-3 py-2 pr-11 outline-none focus:ring-2 focus:ring-green-500" />
              <button type="button" data-toggle-password="#password" aria-label="Show password" class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 p-1">
                <i data-lucide="eye" class="icon-eye w-5 h-5"></i>
                <i data-lucide="eye-off" class="icon-eye-off w-5 h-5 hidden"></i>
              </button>
            </div>
          </div>
          <button class="w-full bg-green-600 hover:bg-green-700 text-white py-2.5 rounded-lg font-medium"><?= $isSignup ? (in_array($activeRole, ['customer', 'vendor', 'supplier', 'delivery'], true) ? ($activeRole === 'customer' ? 'Send email verification code' : 'Send verification code') : 'Create Account') : 'Sign In' ?></button>
          <div class="text-center text-sm text-gray-600">
            <?php if ($isSignup): ?>
              Already have an account? <a href="login.php?role=<?= e($activeRole) ?>&mode=signin" class="text-green-600 font-semibold">Sign In</a>
            <?php elseif (signup_allowed($activeRole)): ?>
              Don't have an account? <a href="login.php?role=<?= e($activeRole) ?>&mode=signup" class="text-green-600 font-semibold">Sign Up</a>
            <?php else: ?>
              <?= e($info['title']) ?> accounts are created by the administrator.
            <?php endif; ?>
          </div>
        </form>
        <?php endif; ?>
        <?php if (false): ?>
          <aside id="phone-signup-preview" aria-labelledby="phone-signup-preview-title" class="mt-7 rounded-2xl border border-amber-300 bg-amber-50/80 p-4 sm:p-5">
            <div class="flex items-start justify-between gap-3">
              <div>
                <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-amber-900">Future customer flow · visual preview only</p>
                <h3 id="phone-signup-preview-title" class="mt-1 text-base font-bold text-stone-900">Phone-first signup (not live)</h3>
              </div>
              <span class="shrink-0 rounded-full bg-white px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-amber-900 border border-amber-200">Not live</span>
            </div>
            <p role="status" class="mt-3 rounded-lg border border-amber-300 bg-amber-100 px-3 py-2 text-xs font-semibold leading-relaxed text-amber-950">Preview only — SMS verification is not connected. Nothing here submits a phone number, sends a code, verifies an OTP, or creates an account.</p>
            <button type="button" data-phone-preview-open aria-expanded="false" aria-controls="phone-preview-flow" class="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-stone-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-stone-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-stone-900">
              <i data-lucide="eye" class="h-4 w-4"></i>Preview phone signup
            </button>
            <div id="phone-preview-flow" class="mt-4 hidden" data-phone-preview-flow>
              <ol role="tablist" class="grid grid-cols-3 gap-1.5 sm:gap-2" aria-label="Phone signup preview steps">
                <li role="presentation"><button id="phone-preview-tab-0" type="button" role="tab" aria-controls="phone-preview-panel-0" data-phone-preview-tab="0" aria-selected="true" tabindex="0" class="w-full rounded-lg border border-amber-400 bg-white px-2 py-2 text-left text-xs font-semibold text-stone-900"><span class="block text-[10px] uppercase tracking-wide text-amber-900">Step 1</span>Phone</button></li>
                <li role="presentation"><button id="phone-preview-tab-1" type="button" role="tab" aria-controls="phone-preview-panel-1" data-phone-preview-tab="1" aria-selected="false" tabindex="-1" class="w-full rounded-lg border border-amber-200 bg-white/70 px-2 py-2 text-left text-xs font-semibold text-stone-700"><span class="block text-[10px] uppercase tracking-wide text-amber-900">Step 2</span>SMS code</button></li>
                <li role="presentation"><button id="phone-preview-tab-2" type="button" role="tab" aria-controls="phone-preview-panel-2" data-phone-preview-tab="2" aria-selected="false" tabindex="-1" class="w-full rounded-lg border border-amber-200 bg-white/70 px-2 py-2 text-left text-xs font-semibold text-stone-700"><span class="block text-[10px] uppercase tracking-wide text-amber-900">Step 3</span>Location</button></li>
              </ol>
              <section id="phone-preview-panel-0" role="tabpanel" aria-labelledby="phone-preview-tab-0" tabindex="0" class="mt-3 rounded-xl border border-amber-200 bg-white p-4" data-phone-preview-panel="0" aria-label="Phone entry preview">
                <p class="text-sm font-bold text-stone-900">Start with your mobile number</p>
                <p class="mt-1 text-xs text-stone-600">A future flow could use this number to identify your customer account.</p>
                <div class="mt-3 flex items-center rounded-lg border border-stone-300 bg-stone-50 px-3 py-2.5 text-sm text-stone-500" aria-hidden="true"><span class="mr-3 border-r border-stone-300 pr-3 font-semibold text-stone-700">+91</span>Mobile number would go here</div>
                <p class="mt-2 text-[11px] font-medium text-stone-500">Display only — this is not an input and is never sent.</p>
              </section>
              <section id="phone-preview-panel-1" role="tabpanel" aria-labelledby="phone-preview-tab-1" tabindex="0" class="mt-3 hidden rounded-xl border border-amber-200 bg-white p-4" data-phone-preview-panel="1" aria-label="SMS code preview" hidden>
                <p class="text-sm font-bold text-stone-900">Enter the SMS code</p>
                <p class="mt-1 text-xs text-stone-600">In a future flow, a code would be sent to the number you entered.</p>
                <div class="mt-3 grid grid-cols-6 gap-2" aria-hidden="true">
                  <?php for ($previewDigit = 0; $previewDigit < 6; $previewDigit++): ?><span class="flex h-10 items-center justify-center rounded-lg border border-stone-300 bg-stone-50 text-lg text-stone-400">–</span><?php endfor; ?>
                </div>
                <p class="mt-2 text-[11px] font-medium text-amber-900">No message is sent. No code can be entered or verified here.</p>
              </section>
              <section id="phone-preview-panel-2" role="tabpanel" aria-labelledby="phone-preview-tab-2" tabindex="0" class="mt-3 hidden rounded-xl border border-amber-200 bg-white p-4" data-phone-preview-panel="2" aria-label="Delivery location preview" hidden>
                <p class="text-sm font-bold text-stone-900">Choose a delivery location</p>
                <p class="mt-1 text-xs text-stone-600">A future flow could help you find nearby stores and set a delivery area.</p>
                <div class="mt-3 flex items-center gap-3 rounded-lg border border-stone-200 bg-stone-50 p-3">
                  <i data-lucide="map-pin" class="h-5 w-5 shrink-0 text-emerald-700"></i>
                  <span><span class="block text-sm font-semibold text-stone-800">Delivery area</span><span class="block text-xs text-stone-500">No location selected</span></span>
                </div>
                <p class="mt-2 text-[11px] font-medium text-stone-500">Location access is not requested in this preview.</p>
              </section>
              <div class="mt-3 flex items-center justify-between gap-3">
                <button type="button" data-phone-preview-back class="rounded-lg border border-stone-300 px-3 py-2 text-xs font-semibold text-stone-700 hover:bg-stone-50 disabled:opacity-40">Back</button>
                <p data-phone-preview-step-label class="text-[11px] font-medium text-stone-600" aria-live="polite">Preview step 1 of 3</p>
                <button type="button" data-phone-preview-next class="rounded-lg bg-emerald-800 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-900">Next preview step</button>
              </div>
            </div>
          </aside>
          <script>
            (function () {
              var preview = document.getElementById('phone-signup-preview');
              if (!preview) return;
              var openButton = preview.querySelector('[data-phone-preview-open]');
              var flow = preview.querySelector('[data-phone-preview-flow]');
              var tabs = Array.prototype.slice.call(preview.querySelectorAll('[data-phone-preview-tab]'));
              var panels = Array.prototype.slice.call(preview.querySelectorAll('[data-phone-preview-panel]'));
              var back = preview.querySelector('[data-phone-preview-back]');
              var next = preview.querySelector('[data-phone-preview-next]');
              var label = preview.querySelector('[data-phone-preview-step-label]');
              var activeStep = 0;
              function showStep(step) {
                activeStep = Math.max(0, Math.min(2, step));
                tabs.forEach(function (tab, index) {
                  var active = index === activeStep;
                  tab.setAttribute('aria-selected', active ? 'true' : 'false');
                  tab.tabIndex = active ? 0 : -1;
                  tab.className = 'w-full rounded-lg border px-2 py-2 text-left text-xs font-semibold ' +
                    (active ? 'border-amber-400 bg-white text-stone-900' : 'border-amber-200 bg-white/70 text-stone-700');
                });
                panels.forEach(function (panel, index) {
                  panel.hidden = index !== activeStep;
                  panel.classList.toggle('hidden', index !== activeStep);
                });
                back.disabled = activeStep === 0;
                next.textContent = activeStep === 2 ? 'Back to first step' : 'Next preview step';
                label.textContent = 'Preview step ' + (activeStep + 1) + ' of 3';
              }
              openButton.addEventListener('click', function () {
                var opening = flow.classList.contains('hidden');
                flow.classList.toggle('hidden', !opening);
                openButton.setAttribute('aria-expanded', opening ? 'true' : 'false');
                openButton.innerHTML = opening
                  ? '<i data-lucide="eye-off" class="h-4 w-4"></i>Close preview'
                  : '<i data-lucide="eye" class="h-4 w-4"></i>Preview phone signup';
                if (window.lucide) window.lucide.createIcons();
              });
              tabs.forEach(function (tab) {
                tab.addEventListener('click', function () { showStep(Number(tab.getAttribute('data-phone-preview-tab'))); });
              });
              back.addEventListener('click', function () { showStep(activeStep - 1); });
              next.addEventListener('click', function () { showStep(activeStep === 2 ? 0 : activeStep + 1); });
              showStep(0);
            })();
          </script>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/partials/foot.php'; ?>
