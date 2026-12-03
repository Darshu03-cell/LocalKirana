<?php
require_once __DIR__ . '/includes/init.php';

$page_title = 'Admin Login · ' . brand_name();
require __DIR__ . '/partials/head.php';
?>
<main class="min-h-screen bg-gradient-to-br from-green-50 to-green-100 flex items-center justify-center p-4">
  <section class="w-full max-w-xl rounded-2xl bg-white p-8 shadow-2xl md:p-12">
    <a href="index.php" class="inline-block mb-8 rounded-lg px-4 py-2 text-gray-700 hover:bg-gray-100">← Back to Home</a>
    <div class="mb-8 text-center">
      <i data-lucide="shield" class="mx-auto mb-4 h-14 w-14 text-green-600"></i>
      <h1 class="text-3xl font-bold text-gray-900">Admin Login</h1>
      <p class="mt-2 text-gray-600">Choose your administrator account type.</p>
    </div>
    <div class="grid gap-4 sm:grid-cols-2">
      <a href="login.php?role=admin&amp;mode=signin" class="rounded-xl border border-gray-200 p-6 text-center transition hover:border-green-500 hover:bg-green-50">
        <i data-lucide="shield" class="mx-auto mb-3 h-8 w-8 text-green-600"></i>
        <span class="block font-semibold text-gray-900">Admin</span>
        <span class="mt-1 block text-sm text-gray-500">Sign in to system administration</span>
      </a>
      <a href="login.php?role=superadmin&amp;mode=signin" class="rounded-xl border border-gray-200 p-6 text-center transition hover:border-green-500 hover:bg-green-50">
        <i data-lucide="shield-check" class="mx-auto mb-3 h-8 w-8 text-green-600"></i>
        <span class="block font-semibold text-gray-900">Super Admin</span>
        <span class="mt-1 block text-sm text-gray-500">Sign in to platform management</span>
      </a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/partials/foot.php'; ?>
