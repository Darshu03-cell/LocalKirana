<?php
require_once __DIR__ . '/includes/init.php';

$search = trim($_GET['q'] ?? '');
$cat    = trim($_GET['cat'] ?? '');
$allProducts = products();
$allVendors  = vendors_list();
$matchingStores = $search === '' ? [] : array_values(array_filter($allVendors, static function (array $vendor) use ($search): bool {
  $query = mb_strtolower($search);
  $details = mb_strtolower(implode(' ', [
    (string) ($vendor['name'] ?? ''),
    (string) ($vendor['address'] ?? ''),
    (string) ($vendor['city'] ?? ''),
  ]));
  return str_contains($details, $query);
}));
$matchingStoreNames = array_column($matchingStores, 'name');
$storesToDisplay = $matchingStores ?: $allVendors;
$activeOffers = active_offers();

// The store the customer is shopping at. Once chosen (?store=ID) it is remembered,
// and every product list / search / category stays inside that store until they
// pick another one (or "All stores", ?store=all).
if (isset($_GET['store'])) {
  if ($_GET['store'] === 'all') unset($_SESSION['shop_store']);
  elseif (find_by_id($allVendors, (int) $_GET['store'])) $_SESSION['shop_store'] = (int) $_GET['store'];
}
$selectedStore = isset($_SESSION['shop_store']) ? find_by_id($allVendors, $_SESSION['shop_store']) : null;
if (!$selectedStore) unset($_SESSION['shop_store']);

$filteredProducts = array_values(array_filter($allProducts, function ($p) use ($search, $cat, $selectedStore, $matchingStoreNames) {
  if ($selectedStore && ($p['vendor'] ?? '') !== $selectedStore['name']) return false;
  $matchSearch = $search === ''
    || str_contains(mb_strtolower($p['name']), mb_strtolower($search))
    || str_contains(mb_strtolower($p['category']), mb_strtolower($search))
    || in_array($p['vendor'] ?? '', $matchingStoreNames, true);
  $matchCat = $cat === '' || strcasecmp((string) ($p['category'] ?? ''), $cat) === 0;
  return $matchSearch && $matchCat;
}));

// Verified delivery partners who have set a location, for "Delivery partners near
// you". Positions are rounded to ~1 km so a partner's home is never exposed.
$nearbyPartners = [];
foreach (assignable_delivery_partners() as $dp) {
  if ($dp['lat'] === null || $dp['lng'] === null) continue;
  $nearbyPartners[] = [
    'name' => $dp['name'], 'vehicle' => $dp['vehicle'] ?: 'Bike', 'photo' => $dp['photo'] ?: '',
    'rating' => (float) ($dp['rating'] ?? 0), 'lat' => round((float) $dp['lat'], 2), 'lng' => round((float) $dp['lng'], 2),
  ];
}

$me        = current_user();
$isCustomer = $me && ($me['role'] ?? '') === 'customer';
$cartCount = cart_total_items();
$brand     = brand_name();
$cats      = $CATEGORIES ?? [];

// Regular / Family Stores this customer has marked.
$favIds    = $isCustomer ? favorite_store_ids($me['email'] ?? '') : [];
$favStores = $isCustomer ? favorite_stores_list($me['email'] ?? '') : [];

// Surface shops with an active catalog, using only their stored ratings and
// the number of in-stock products already listed in the marketplace.
$recommendedStores = [];
foreach ($allVendors as $vendor) {
  $availableCount = 0;
  foreach ($allProducts as $product) {
    if (($product['vendor'] ?? '') === ($vendor['name'] ?? '') && (int) ($product['stock'] ?? 0) > 0) {
      $availableCount++;
    }
  }
  if ($availableCount > 0) {
    $vendor['_available_count'] = $availableCount;
    $recommendedStores[] = $vendor;
  }
}
usort($recommendedStores, static function (array $a, array $b): int {
  $ratingOrder = (float) ($b['rating'] ?? 0) <=> (float) ($a['rating'] ?? 0);
  return $ratingOrder !== 0
    ? $ratingOrder
    : ((int) $b['_available_count'] <=> (int) $a['_available_count']);
});
$recommendedStores = array_slice($recommendedStores, 0, 4);
$profileHref = $me
  ? (($me['role'] ?? '') === 'customer' ? 'profile.php' : dashboard_for($me['role']))
  : 'login.php';
$profileLabel = $me ? (trim((string) ($me['name'] ?? '')) ?: 'My profile') : 'Sign in';
$headerLocation = $me && !empty($me['city']) ? $me['city'] : 'Choose area';
$showLocationPrompt = !empty($_SESSION['show_location_choice']);
unset($_SESSION['show_location_choice']);

/** Small 5-star rating row. */
function stars_html($rating): string {
  $r = (float) $rating;
  $html = '<span class="inline-flex items-center gap-0.5">';
  for ($i = 1; $i <= 5; $i++) {
    $cls = $i <= round($r) ? 'text-amber-400 fill-amber-400' : 'text-gray-300';
    $html .= '<i data-lucide="star" class="w-3.5 h-3.5 ' . $cls . '"></i>';
  }
  return $html . '</span>';
}

/** One store card, reused for the Regular Stores row and the Nearby Stores grid. */
function store_card(array $vendor, bool $isCustomer, array $favIds, ?array $selected = null): void {
  $isFav = in_array((int) $vendor['id'], $favIds, true);
  $isSel = $selected && (int) $selected['id'] === (int) $vendor['id'];
  $geoAddr = trim(($vendor['address'] ?? '') . (trim($vendor['city'] ?? '') !== '' ? ', ' . $vendor['city'] : ''));
  ?>
  <div data-store-card data-lat="<?= e($vendor['lat'] ?? '') ?>" data-lng="<?= e($vendor['lng'] ?? '') ?>" data-geo-address="<?= e($geoAddr) ?>"
       class="group snap-start shrink-0 w-[min(84vw,340px)] sm:w-auto bg-white rounded-xl border overflow-hidden hover:shadow-lg transition-shadow duration-200 <?= $isSel ? 'border-green-500 ring-2 ring-green-300' : ($isFav ? 'border-green-300 ring-1 ring-green-200' : 'border-gray-200') ?>">
    <div class="relative h-32 sm:h-36 overflow-hidden">
      <img src="<?= e($vendor['image']) ?>" alt="<?= e($vendor['name']) ?>" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300" />
      <div class="absolute inset-0 bg-gradient-to-t from-black/40 to-transparent"></div>
      <div class="absolute top-3 left-3 flex flex-col items-start gap-1.5">
        <?php if (!empty($vendor['verified'])): ?>
          <span class="inline-flex items-center gap-1 bg-white/95 text-green-700 text-xs font-semibold px-2.5 py-1 rounded-full shadow-sm"><i data-lucide="badge-check" class="w-3.5 h-3.5"></i>Verified</span>
        <?php endif; ?>
        <?php if (!empty($vendor['hygiene_verified'])): ?>
          <span class="inline-flex items-center gap-1 bg-teal-600 text-white text-xs font-semibold px-2.5 py-1 rounded-full shadow-sm"><i data-lucide="shield-check" class="w-3.5 h-3.5"></i>Hygiene Certified</span>
        <?php endif; ?>
        <?php if ($isFav): ?>
          <span class="inline-flex items-center gap-1 bg-amber-500 text-white text-xs font-semibold px-2.5 py-1 rounded-full shadow-sm"><i data-lucide="heart" class="w-3.5 h-3.5 fill-white"></i>Regular Store</span>
        <?php endif; ?>
      </div>
      <span data-distance class="hidden absolute bottom-3 left-3 inline-flex items-center gap-1 bg-blue-600 text-white text-xs font-semibold px-2.5 py-1 rounded-full shadow-sm"></span>
      <?php if ((float) ($vendor['rating'] ?? 0) > 0): ?>
        <span class="absolute top-3 right-3 inline-flex items-center gap-1 bg-white/95 text-gray-800 text-xs font-semibold px-2 py-1 rounded-full shadow-sm"><i data-lucide="star" class="w-3.5 h-3.5 text-amber-400 fill-amber-400"></i><?= e(number_format((float) $vendor['rating'], 1)) ?></span>
      <?php endif; ?>
    </div>
    <div class="p-4">
      <h3 class="font-bold text-lg text-gray-900 truncate"><?= e($vendor['name']) ?></h3>
      <p class="text-gray-500 text-sm mt-1 flex items-center gap-1.5"><i data-lucide="map-pin" class="w-4 h-4 shrink-0"></i><span class="truncate"><?= e($vendor['address'] ?: $vendor['city'] ?: 'Local store') ?></span></p>
      <?php if (!empty($vendor['deliveryTime'])): ?><p class="text-gray-500 text-sm mt-1 flex items-center gap-1.5"><i data-lucide="clock" class="w-4 h-4 shrink-0"></i><?= e($vendor['deliveryTime']) ?></p><?php endif; ?>
      <?php if ($isCustomer): ?>
        <form method="post" action="actions.php" class="mt-3">
          <input type="hidden" name="do" value="toggle_favorite" />
          <input type="hidden" name="vendor_id" value="<?= e($vendor['id']) ?>" />
          <input type="hidden" name="redirect" value="index.php#stores" />
          <button class="w-full inline-flex items-center justify-center gap-2 py-2 rounded-lg font-medium transition-colors text-sm <?= $isFav ? 'bg-amber-50 text-amber-700 border border-amber-200 hover:bg-amber-100' : 'border border-gray-200 text-gray-600 hover:border-amber-300 hover:text-amber-700' ?>">
            <i data-lucide="heart" class="w-4 h-4 <?= $isFav ? 'fill-amber-500 text-amber-500' : '' ?>"></i><?= $isFav ? 'Regular / Family Store' : 'Mark as Regular Store' ?>
          </button>
        </form>
      <?php endif; ?>
      <?php if ($isSel): ?>
        <a href="shop.php?store=<?= (int) $vendor['id'] ?>" class="mt-3 flex items-center justify-center gap-1.5 w-full bg-green-600 text-white font-medium py-2 rounded-lg"><i data-lucide="check" class="w-4 h-4"></i>Shopping here</a>
      <?php else: ?>
        <a href="shop.php?store=<?= (int) $vendor['id'] ?>" class="mt-3 block text-center w-full border border-green-600 text-green-700 hover:bg-green-600 hover:text-white font-medium py-2 rounded-lg transition-colors">Shop at this store</a>
      <?php endif; ?>
    </div>
  </div>
  <?php
}

$page_title = $brand;
require __DIR__ . '/partials/head.php';
?>
<div class="min-h-screen bg-gray-50">
  <style>
    .storefront-rail { scrollbar-width: none; -ms-overflow-style: none; }
    .storefront-rail::-webkit-scrollbar { display: none; }
    @media (max-width: 430px) {
      .storefront-rail { scrollbar-width: thin; -ms-overflow-style: auto; scrollbar-color: #047857 #e7e5e4; }
      .storefront-rail::-webkit-scrollbar { display: block; height: 4px; }
      .storefront-rail::-webkit-scrollbar-track { background: #e7e5e4; border-radius: 999px; }
      .storefront-rail::-webkit-scrollbar-thumb { background: #047857; border-radius: 999px; }
      .recommended-stores-heading { align-items: flex-start; flex-direction: column; gap: 0.5rem; }
    }
    @media (max-width: 359px) {
      .mobile-product-grid { grid-template-columns: minmax(0, 1fr); }
    }
  </style>
  <div id="location-choice" class="fixed inset-0 z-[80] hidden items-center justify-center bg-stone-950/55 p-4" data-show-on-login="<?= $showLocationPrompt ? 'true' : 'false' ?>">
    <section role="dialog" aria-modal="true" aria-labelledby="location-choice-title" class="w-full max-w-md rounded-2xl border border-stone-200 bg-[#fffdf7] p-5 shadow-2xl sm:p-6">
      <div class="flex items-start gap-3">
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-emerald-100 text-emerald-800"><i data-lucide="map-pin" class="h-5 w-5"></i></span>
        <div class="min-w-0 flex-1">
          <p class="text-xs font-bold uppercase tracking-[0.15em] text-emerald-800">A little closer to home</p>
          <h2 id="location-choice-title" class="mt-1 text-xl font-bold text-stone-900">Choose your area</h2>
        </div>
        <button type="button" data-location-dismiss aria-label="Close location choice" class="rounded-lg p-2 text-stone-500 hover:bg-stone-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-700"><i data-lucide="x" class="h-5 w-5"></i></button>
      </div>
      <p class="mt-3 text-sm leading-relaxed text-stone-600">Share your current location to sort nearby stores first. Your location stays in this browser and is not saved as a delivery address.</p>
      <p id="location-choice-status" class="mt-3 hidden rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-900" role="status" aria-live="polite"></p>
      <div class="mt-5 grid grid-cols-1 gap-2 sm:grid-cols-2">
        <button type="button" data-location-use class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-emerald-800 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800"><i data-lucide="locate-fixed" class="h-4 w-4"></i>Use current location</button>
        <button type="button" data-location-dismiss class="min-h-11 rounded-lg border border-stone-300 px-4 py-3 text-sm font-semibold text-stone-700 hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-700">Browse without it</button>
      </div>
      <p class="mt-3 text-xs text-stone-500">You can choose or refresh your location any time from Nearby stores.</p>
    </section>
  </div>
  <!-- Header -->
  <header class="bg-white border-b border-stone-200 sticky top-0 z-50">
    <div class="max-w-7xl mx-auto px-3 sm:px-4 py-2 grid grid-cols-[minmax(0,1fr)_auto] lg:grid-cols-[auto_minmax(0,1fr)_auto] gap-x-2 sm:gap-x-3 gap-y-2 items-center">
      <a href="index.php" class="flex min-w-0 items-center gap-2 shrink-0" aria-label="<?= e($brand) ?> home">
        <span class="inline-flex items-center justify-center w-9 h-9 sm:w-10 sm:h-10 shrink-0 rounded-xl bg-emerald-700 text-white"><i data-lucide="shopping-basket" class="w-5 h-5"></i></span>
        <span class="min-w-0 whitespace-nowrap text-[15px] sm:text-lg md:text-xl font-extrabold tracking-tight text-stone-900"><span class="sm:hidden">Local Kirana</span><span class="hidden sm:inline"><?= e($brand) ?></span></span>
      </a>

      <div class="hidden lg:flex min-w-0 items-center gap-2">
        <button type="button" data-header-near-me <?= $allVendors ? '' : 'disabled' ?> class="flex min-w-0 shrink-0 items-center gap-2 text-left rounded-lg px-2.5 py-1.5 hover:bg-emerald-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-600 disabled:opacity-50" aria-label="Choose your delivery location">
          <i data-lucide="map-pin" class="w-4 h-4 text-emerald-700 shrink-0"></i>
          <span class="min-w-0"><span class="block text-[10px] uppercase tracking-[0.14em] font-bold text-stone-500">Delivering to</span><span data-header-location-label class="block text-sm font-semibold text-stone-900 truncate max-w-36"><?= e($headerLocation) ?></span></span>
        </button>
        <form action="index.php#products" method="get" class="flex min-h-11 items-center gap-2 bg-stone-100 border border-stone-200 rounded-xl px-3 min-w-0 flex-1">
          <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>" /><?php endif; ?>
          <?php if ($selectedStore): ?><input type="hidden" name="store" value="<?= (int) $selectedStore['id'] ?>" /><?php endif; ?>
          <i data-lucide="search" class="w-4 h-4 text-stone-500 shrink-0"></i>
          <input name="q" value="<?= e($search) ?>" placeholder="Search products or stores..." aria-label="Search products or stores" class="h-11 w-0 flex-1 min-w-0 border-0 bg-transparent outline-none text-sm text-stone-900 placeholder:text-stone-500" />
          <button class="text-sm font-semibold text-emerald-800 hover:text-emerald-950">Search</button>
        </form>
      </div>

      <nav class="flex items-center justify-end gap-0.5 sm:gap-1 text-sm">
        <a href="index.php#stores" class="hidden lg:inline-flex px-2.5 py-2 rounded-lg text-stone-600 hover:text-stone-900 hover:bg-stone-100 font-medium">Stores</a>
        <?php if ($me): ?>
          <?php if (($me['role'] ?? '') === 'customer'): ?>
            <a href="orders.php" class="hidden lg:inline-flex px-2.5 py-2 rounded-lg text-stone-600 hover:text-stone-900 hover:bg-stone-100 font-medium">My Orders</a>
          <?php endif; ?>
        <?php endif; ?>
        <a href="<?= e($profileHref) ?>" class="inline-flex items-center gap-2 px-1.5 sm:px-2.5 py-2 rounded-lg text-stone-700 hover:bg-stone-100 font-medium" aria-label="<?= e($profileLabel) ?>">
          <span class="inline-flex items-center justify-center w-8 h-8 rounded-full bg-amber-100 text-amber-900"><i data-lucide="user-round" class="w-4 h-4"></i></span>
          <span class="hidden xl:inline max-w-24 truncate"><?= e($profileLabel) ?></span>
        </a>
        <?php if (!$me): ?><a href="login.php?role=customer&amp;mode=signup" class="hidden sm:inline-flex px-3 py-2 rounded-lg text-emerald-800 hover:bg-emerald-50 font-semibold">Join</a><?php endif; ?>
        <?php if ($me): ?><a href="logout.php" aria-label="Log out" class="inline-flex items-center gap-1.5 px-2 py-2 rounded-lg text-stone-600 hover:bg-stone-100 font-medium"><i data-lucide="log-out" class="w-4 h-4"></i><span class="hidden lg:inline">Logout</span></a><?php endif; ?>
        <a href="cart.php" class="relative inline-flex min-h-11 min-w-11 items-center justify-center gap-1.5 bg-emerald-700 hover:bg-emerald-800 text-white px-2.5 sm:px-3 py-2 rounded-lg font-semibold ml-0.5 sm:ml-1">
          <i data-lucide="shopping-bag" class="w-4 h-4"></i><span class="hidden sm:inline">Cart</span>
          <span data-cart-count class="<?= $cartCount > 0 ? '' : 'hidden ' ?>absolute -top-2 -right-2 bg-amber-500 text-white text-xs font-bold rounded-full min-w-[1.25rem] h-5 px-1 flex items-center justify-center ring-2 ring-white"><?= $cartCount ?></span>
        </a>
      </nav>
      <div class="lg:hidden col-span-2 grid grid-cols-[minmax(7rem,auto)_minmax(0,1fr)] sm:grid-cols-[auto_minmax(0,1fr)] items-center gap-2">
        <button type="button" data-header-near-me <?= $allVendors ? '' : 'disabled' ?> class="flex min-h-11 min-w-0 items-center gap-1.5 px-2 py-2 text-left rounded-lg hover:bg-emerald-50 disabled:opacity-50" aria-label="Choose your delivery location">
          <i data-lucide="map-pin" class="w-4 h-4 text-emerald-700 shrink-0"></i>
          <span data-header-location-label class="min-w-0 flex-1 text-xs font-semibold text-stone-800 truncate"><?= e($headerLocation) ?></span>
        </button>
        <form action="index.php#products" method="get" class="flex min-h-11 items-center gap-2 bg-stone-100 border border-stone-200 rounded-xl px-3 min-w-0">
          <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>" /><?php endif; ?>
          <?php if ($selectedStore): ?><input type="hidden" name="store" value="<?= (int) $selectedStore['id'] ?>" /><?php endif; ?>
          <i data-lucide="search" class="w-4 h-4 text-stone-500 shrink-0"></i>
          <input name="q" value="<?= e($search) ?>" placeholder="Search products" aria-label="Search products and stores" class="h-11 w-0 flex-1 min-w-0 border-0 bg-transparent outline-none text-sm text-stone-900 placeholder:text-stone-500" />
        </form>
      </div>
    </div>
  </header>

  <!-- Quick category navigation -->
  <nav class="bg-white border-b border-stone-200" aria-label="Shop categories">
    <div class="max-w-7xl mx-auto px-4">
      <?php $allItemsHref = 'index.php?' . ($search !== '' ? 'q=' . urlencode($search) . '&' : '') . ($selectedStore ? 'store=' . (int) $selectedStore['id'] : '') . '#products'; ?>
      <div class="storefront-rail flex items-center gap-2 overflow-x-auto py-2.5">
        <a href="<?= e($allItemsHref) ?>" <?= $cat === '' ? 'aria-current="page"' : '' ?> class="shrink-0 rounded-full px-3.5 py-2 text-sm font-semibold transition-colors <?= $cat === '' ? 'bg-emerald-800 text-white' : 'text-stone-700 hover:bg-emerald-50 hover:text-emerald-900' ?>">All items</a>
        <?php foreach ($cats as $category): ?>
          <?php $categoryHref = 'index.php?cat=' . urlencode($category['name']) . ($search !== '' ? '&q=' . urlencode($search) : '') . ($selectedStore ? '&store=' . (int) $selectedStore['id'] : '') . '#products'; ?>
          <a href="<?= e($categoryHref) ?>" <?= strcasecmp($cat, $category['name']) === 0 ? 'aria-current="page"' : '' ?> class="shrink-0 rounded-full px-3.5 py-2 text-sm font-medium transition-colors <?= strcasecmp($cat, $category['name']) === 0 ? 'bg-emerald-800 text-white' : 'text-stone-700 hover:bg-emerald-50 hover:text-emerald-900' ?>"><?= e($category['name']) ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </nav>

  <!-- Compact storefront introduction -->
  <section class="bg-[#f7f6ef] px-4 py-4 md:py-5">
    <div class="relative mx-auto flex max-w-7xl items-center justify-between gap-5 overflow-hidden rounded-2xl bg-emerald-800 px-5 py-5 text-white sm:px-7 md:px-9">
      <div class="pointer-events-none absolute -right-10 -top-20 h-56 w-56 rounded-full border-[28px] border-white/5"></div>
      <div class="relative max-w-2xl">
        <p class="mb-1 inline-flex items-center gap-1.5 text-xs font-bold uppercase tracking-[0.16em] text-emerald-100"><i data-lucide="store" class="h-3.5 w-3.5"></i>Good things, close to home</p>
        <h1 class="text-xl font-extrabold leading-tight sm:text-2xl md:text-3xl"><?= e(brand_tagline()) ?></h1>
        <p class="mt-1.5 max-w-xl text-sm text-emerald-50">Browse neighbourhood stores, find everyday essentials, and choose where you shop.</p>
        <a href="#products" class="mt-3 inline-flex items-center gap-1.5 text-sm font-bold text-white underline decoration-white/50 underline-offset-4 hover:decoration-white">Browse products <i data-lucide="arrow-down" class="h-4 w-4"></i></a>
      </div>
      <div class="relative hidden shrink-0 border-l border-white/20 pl-7 text-right sm:block">
        <p class="text-2xl font-extrabold"><?= count($allProducts) ?></p>
        <p class="text-xs text-emerald-100">products listed</p>
        <p class="mt-2 text-lg font-bold"><?= count($allVendors) ?></p>
        <p class="text-xs text-emerald-100">local stores</p>
      </div>
    </div>
  </section>

  <!-- Shop by category -->
  <section class="bg-[#f7f6ef] pb-5">
    <div class="mx-auto max-w-7xl px-4">
      <div class="mb-3 flex items-center justify-between gap-3">
        <h2 class="text-lg font-bold text-stone-900">Shop by category</h2>
        <a href="<?= e($allItemsHref) ?>" class="shrink-0 text-sm font-semibold text-emerald-800 hover:underline">View all</a>
      </div>
      <?php if ($cats): ?>
        <div class="storefront-rail flex snap-x snap-mandatory gap-2.5 overflow-x-auto pb-1" aria-label="Browse product categories">
          <?php foreach ($cats as $i => $category): ?>
            <?php $categoryHref = 'index.php?cat=' . urlencode($category['name']) . ($search !== '' ? '&q=' . urlencode($search) : '') . ($selectedStore ? '&store=' . (int) $selectedStore['id'] : '') . '#products'; ?>
            <a href="<?= e($categoryHref) ?>" class="group flex w-32 shrink-0 snap-start items-center gap-2.5 rounded-xl border <?= strcasecmp($cat, $category['name']) === 0 ? 'border-emerald-500 ring-1 ring-emerald-200' : 'border-stone-200' ?> bg-white p-2.5 hover:border-emerald-400 hover:shadow-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-700 sm:w-40">
              <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg <?= $i % 3 === 0 ? 'bg-emerald-50' : ($i % 3 === 1 ? 'bg-amber-50' : 'bg-orange-50') ?> text-xl" aria-hidden="true"><?= e($category['icon']) ?></span>
              <span class="text-xs font-semibold leading-tight text-stone-800"><?= e($category['name']) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <p class="text-sm text-stone-600">Categories will appear here as they are added to the catalog.</p>
      <?php endif; ?>
    </div>
  </section>

  <!-- Nearby Stores -->
  <section id="stores" class="bg-stone-50 py-7 md:py-9">
    <div class="max-w-7xl mx-auto px-4">
      <div class="flex items-end justify-between mb-4">
        <div>
          <h2 class="text-xl md:text-2xl font-bold text-gray-900">Nearby stores</h2>
          <p class="text-gray-500 mt-1"><?= $isCustomer ? 'Tap the heart to save a shop as your Regular / Family Store' : 'Shop from trusted local kirana stores' ?></p>
        </div>
      </div>
      <?php if ($allVendors): ?>
        <!-- Near me: uses the browser's location (only if the customer allows it) -->
        <div class="bg-white border border-emerald-100 rounded-xl p-3 mb-4 flex items-center justify-between gap-3 flex-wrap">
          <p class="text-sm text-gray-600 flex items-center gap-2"><i data-lucide="locate-fixed" class="w-5 h-5 text-blue-600 shrink-0"></i>
            <span data-near-status>Allow location to see the shops and delivery partners closest to you.</span></p>
          <button type="button" data-near-me class="inline-flex items-center gap-2 bg-emerald-700 hover:bg-emerald-800 text-white text-sm font-semibold px-4 py-2 rounded-lg"><i data-lucide="navigation" class="w-4 h-4"></i>Use my location</button>
        </div>
        <div id="near-partners" class="hidden mb-8">
          <h3 class="text-lg font-bold text-gray-900 mb-3 flex items-center gap-2"><i data-lucide="bike" class="w-5 h-5 text-emerald-700"></i>Delivery partners near you</h3>
          <div id="near-partners-grid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3"></div>
        </div>
        <div id="store-grid" class="storefront-rail -mx-4 flex snap-x snap-mandatory gap-3 overflow-x-auto px-4 pb-2 sm:mx-0 sm:grid sm:grid-cols-2 sm:overflow-visible sm:px-0 sm:pb-0 lg:grid-cols-3">
          <?php foreach ($storesToDisplay as $vendor): store_card($vendor, $isCustomer, $favIds, $selectedStore); endforeach; ?>
        </div>
      <?php else: ?>
        <div class="bg-white rounded-2xl border border-dashed border-gray-300 p-12 text-center">
          <i data-lucide="store" class="w-12 h-12 text-gray-300 mx-auto mb-3"></i>
          <p class="text-gray-500">No stores yet. Vendors who sign up will appear here.</p>
          <a href="login.php?role=vendor&mode=signup" class="inline-block mt-4 bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm">Register your store</a>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- Recommended Stores -->
  <section id="recommended" class="border-b border-stone-200 bg-white py-7 md:py-9">
    <div class="max-w-7xl mx-auto px-4">
      <div class="recommended-stores-heading flex items-end justify-between gap-4 mb-4">
        <div>
          <p class="text-xs uppercase tracking-[0.16em] font-bold text-emerald-800 mb-1">Good places to start</p>
          <h2 class="text-xl md:text-2xl font-bold text-stone-900">Recommended stores</h2>
          <p class="text-sm text-stone-600 mt-1">Based on store ratings and in-stock items.</p>
        </div>
        <a href="#stores" class="shrink-0 text-sm font-semibold text-emerald-800 hover:text-emerald-950">All nearby stores <span aria-hidden="true">→</span></a>
      </div>
      <?php if ($recommendedStores): ?>
        <div class="storefront-rail flex gap-4 overflow-x-auto pb-3 snap-x snap-mandatory" aria-label="Recommended local stores">
          <?php foreach ($recommendedStores as $vendor): ?>
            <?php
              $isFav = in_array((int) $vendor['id'], $favIds, true);
              $isSel = $selectedStore && (int) $selectedStore['id'] === (int) $vendor['id'];
              $vendorAddress = trim((string) ($vendor['address'] ?? ''));
              if ($vendorAddress === '') $vendorAddress = trim((string) ($vendor['city'] ?? '')) ?: 'Local store';
            ?>
            <article class="snap-start shrink-0 w-72 sm:w-80 overflow-hidden rounded-xl border <?= $isSel ? 'border-emerald-500 ring-2 ring-emerald-200' : 'border-stone-200' ?> bg-white">
              <a href="shop.php?store=<?= (int) $vendor['id'] ?>" class="group relative block h-40 overflow-hidden bg-stone-100">
                <img src="<?= e($vendor['image'] ?? '') ?>" alt="<?= e($vendor['name']) ?>" class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105" loading="lazy" />
                <span class="absolute inset-0 bg-gradient-to-t from-black/50 via-transparent to-transparent"></span>
                <?php if (!empty($vendor['verified'])): ?><span class="absolute left-3 top-3 inline-flex items-center gap-1 rounded-full bg-white px-2.5 py-1 text-xs font-semibold text-emerald-800"><i data-lucide="badge-check" class="w-3.5 h-3.5"></i>Verified</span><?php endif; ?>
                <?php if ((float) ($vendor['rating'] ?? 0) > 0): ?><span class="absolute right-3 top-3 inline-flex items-center gap-1 rounded-full bg-white px-2.5 py-1 text-xs font-bold text-stone-900"><i data-lucide="star" class="w-3.5 h-3.5 fill-amber-400 text-amber-400"></i><?= e(number_format((float) $vendor['rating'], 1)) ?></span><?php endif; ?>
                <span class="absolute bottom-3 left-3 text-white font-semibold"><?= e($vendor['name']) ?></span>
              </a>
              <div class="p-4">
                <p class="flex items-center gap-1.5 text-sm text-stone-600"><i data-lucide="map-pin" class="w-4 h-4 shrink-0 text-stone-500"></i><span class="truncate"><?= e($vendorAddress) ?></span></p>
                <p class="mt-2 text-xs font-semibold uppercase tracking-wide text-emerald-800"><?= (int) $vendor['_available_count'] ?> in-stock item<?= (int) $vendor['_available_count'] === 1 ? '' : 's' ?> listed</p>
                <div class="mt-4 flex items-center gap-2">
                  <?php if ($isCustomer): ?>
                    <form method="post" action="actions.php" class="shrink-0">
                      <input type="hidden" name="do" value="toggle_favorite" />
                      <input type="hidden" name="vendor_id" value="<?= (int) $vendor['id'] ?>" />
                      <input type="hidden" name="redirect" value="index.php#recommended" />
                      <button type="submit" aria-label="<?= $isFav ? 'Remove ' : 'Save ' ?><?= e($vendor['name']) ?><?= $isFav ? ' from regular stores' : ' as a regular store' ?>" class="inline-flex items-center justify-center w-10 h-10 rounded-lg border <?= $isFav ? 'border-amber-300 bg-amber-50 text-amber-700' : 'border-stone-200 text-stone-600 hover:border-amber-300 hover:text-amber-700' ?>">
                        <i data-lucide="heart" class="w-4 h-4 <?= $isFav ? 'fill-amber-500 text-amber-500' : '' ?>"></i>
                      </button>
                    </form>
                  <?php endif; ?>
                  <a href="shop.php?store=<?= (int) $vendor['id'] ?>" class="flex-1 inline-flex items-center justify-center gap-1.5 rounded-lg <?= $isSel ? 'bg-emerald-800' : 'bg-emerald-700 hover:bg-emerald-800' ?> px-3 py-2.5 text-sm font-semibold text-white">
                    <i data-lucide="<?= $isSel ? 'check' : 'shopping-basket' ?>" class="w-4 h-4"></i><?= $isSel ? 'Shopping here' : 'Shop this store' ?>
                  </a>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="rounded-xl border border-dashed border-stone-300 bg-stone-50 px-5 py-8 text-center">
          <i data-lucide="store" class="mx-auto mb-2 h-8 w-8 text-stone-400"></i>
          <p class="font-semibold text-stone-800">No recommended stores just yet</p>
          <p class="mt-1 text-sm text-stone-600">Stores with in-stock items will be featured here.</p>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- Offers -->
  <?php if ($activeOffers): ?>
    <section class="py-6 bg-amber-50 border-y border-amber-100">
      <div class="max-w-7xl mx-auto px-4">
        <div class="flex items-center gap-2 mb-4"><i data-lucide="badge-percent" class="w-5 h-5 text-amber-600"></i><h2 class="text-xl font-bold text-gray-900">Offers for you</h2></div>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
          <?php foreach ($activeOffers as $offer): ?>
            <div class="bg-white border border-amber-200 rounded-xl p-4 flex items-start justify-between gap-4">
              <div><p class="text-xs font-semibold uppercase tracking-wide text-amber-600 mb-1"><?= e($offer['discount']) ?></p><h3 class="font-bold text-gray-900"><?= e($offer['title']) ?></h3><?php if ($offer['description'] !== ''): ?><p class="text-sm text-gray-500 mt-1"><?= e($offer['description']) ?></p><?php endif; ?><?php if ($offer['code'] !== ''): ?><p class="inline-flex mt-3 bg-gray-100 rounded px-2 py-1 text-xs font-mono font-semibold text-gray-700">Code: <?= e($offer['code']) ?></p><?php endif; ?></div>
              <a href="#products" class="shrink-0 text-sm font-medium text-green-700 hover:text-green-800">Shop now</a>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </section>
  <?php endif; ?>

  <!-- Regular / Family Stores -->
  <?php if ($isCustomer && $favStores): ?>
    <section class="py-6 bg-white border-b border-gray-100">
      <div class="max-w-7xl mx-auto px-4">
        <div class="flex items-center gap-2 mb-4"><i data-lucide="heart" class="w-5 h-5 text-amber-500 fill-amber-500"></i><h2 class="text-xl font-bold text-gray-900">Your Regular / Family Stores</h2></div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          <?php foreach ($favStores as $vendor): store_card($vendor, $isCustomer, $favIds, $selectedStore); endforeach; ?>
        </div>
      </div>
    </section>
  <?php endif; ?>

  <!-- Products -->
  <section id="products" class="py-8 md:py-10 bg-white">
    <div class="max-w-7xl mx-auto px-4">
      <div class="flex flex-col md:flex-row md:items-end justify-between gap-3 mb-4">
        <div>
          <h2 class="text-2xl md:text-3xl font-bold text-gray-900"><?= $selectedStore ? 'Products at ' . e($selectedStore['name']) : 'Products' ?></h2>
          <p class="text-gray-500 mt-1"><?= count($filteredProducts) ?> item<?= count($filteredProducts) === 1 ? '' : 's' ?> available<?= $cat !== '' ? ' in ' . e($cat) : '' ?><?= $selectedStore ? '' : ' from all stores' ?></p>
        </div>
        <form action="index.php#products" method="get" class="flex items-center gap-2 bg-gray-100 rounded-lg px-3 py-2 w-full md:w-80">
          <?php if ($cat !== ''): ?><input type="hidden" name="cat" value="<?= e($cat) ?>" /><?php endif; ?>
          <?php if ($selectedStore): ?><input type="hidden" name="store" value="<?= (int) $selectedStore['id'] ?>" /><?php endif; ?>
          <i data-lucide="search" class="w-5 h-5 text-gray-400 shrink-0"></i>
          <input name="q" value="<?= e($search) ?>" placeholder="Search products..." class="flex-1 border-0 bg-transparent outline-none text-sm" />
        </form>
      </div>

      <?php if ($selectedStore): ?>
        <div class="flex items-center justify-between gap-3 flex-wrap bg-green-50 border border-green-200 rounded-xl px-4 py-3 mb-5">
          <p class="text-sm text-green-800 flex items-center gap-2"><i data-lucide="store" class="w-4 h-4 shrink-0"></i>You're shopping at <strong><?= e($selectedStore['name']) ?></strong> — only its products are shown.</p>
          <div class="flex items-center gap-2 text-sm">
            <a href="index.php#stores" class="font-medium text-green-700 hover:underline">Change store</a>
            <span class="text-green-300">|</span>
            <a href="index.php?store=all#products" class="font-medium text-gray-600 hover:underline">Browse all stores</a>
          </div>
        </div>
      <?php elseif ($allVendors): ?>
        <p class="text-sm text-gray-500 mb-5 flex items-center gap-2"><i data-lucide="info" class="w-4 h-4"></i>Tip: pick a store above (“Shop at this store”) to see only that shop's products.</p>
      <?php endif; ?>

      <!-- Category chips -->
      <div class="storefront-rail flex items-center gap-2 overflow-x-auto pb-3 mb-4 -mx-1 px-1">
        <a href="index.php?<?= $search !== '' ? 'q=' . urlencode($search) . '&' : '' ?><?= $selectedStore ? 'store=' . (int) $selectedStore['id'] . '&' : '' ?>#products" class="shrink-0 inline-flex items-center gap-1.5 px-4 py-2 rounded-full text-sm font-medium border transition-colors <?= $cat === '' ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-600 border-gray-200 hover:border-green-300' ?>">All</a>
        <?php foreach ($cats as $c): ?>
          <a href="index.php?cat=<?= urlencode($c['name']) ?><?= $search !== '' ? '&q=' . urlencode($search) : '' ?><?= $selectedStore ? '&store=' . (int) $selectedStore['id'] : '' ?>#products" class="shrink-0 inline-flex items-center gap-1.5 px-4 py-2 rounded-full text-sm font-medium border transition-colors <?= strcasecmp($cat, $c['name']) === 0 ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-600 border-gray-200 hover:border-green-300' ?>">
            <span><?= $c['icon'] ?></span><?= e($c['name']) ?>
          </a>
        <?php endforeach; ?>
      </div>

      <?php if ($filteredProducts): ?>
        <div class="mobile-product-grid grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3 sm:gap-4">
          <?php foreach ($filteredProducts as $product): $stock = (int) $product['stock']; ?>
            <div id="p-<?= (int) $product['id'] ?>" class="scroll-mt-24 group bg-white border border-gray-200 rounded-xl overflow-hidden hover:shadow-lg transition-shadow duration-200 flex flex-col">
              <div class="relative aspect-[4/3] overflow-hidden bg-gray-100">
                <img src="<?= e($product['image']) ?>" alt="<?= e($product['name']) ?>" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300" />
                <span class="absolute top-3 left-3 bg-white/95 text-gray-700 text-xs font-medium px-2 py-0.5 rounded-full shadow-sm"><?= e($product['category']) ?></span>
                <?php if (!empty($product['hygiene_verified'])): ?>
                  <span aria-label="Hygiene verified" title="Hygiene verified" class="absolute top-3 right-3 inline-flex items-center gap-1 bg-teal-600 text-white text-[10px] sm:text-xs font-semibold px-1.5 sm:px-2 py-0.5 rounded-full shadow-sm"><i data-lucide="shield-check" class="w-3 h-3"></i><span class="sr-only sm:not-sr-only">Hygiene</span></span>
                <?php endif; ?>
                <?php if ($stock <= 0): ?>
                  <div class="absolute inset-0 bg-white/60 flex items-center justify-center"><span class="bg-gray-900 text-white text-xs font-semibold px-3 py-1 rounded-full">Out of stock</span></div>
                <?php endif; ?>
              </div>
              <div class="p-4 flex flex-col flex-1">
                <h3 class="font-semibold text-gray-900 leading-snug line-clamp-1" title="<?= e($product['name']) ?>"><?= e($product['name']) ?></h3>
                <?php if (!empty($product['brand'])): ?>
                  <p class="text-xs text-gray-500 mt-0.5">by <span class="font-medium text-gray-700"><?= e($product['brand']) ?></span></p>
                <?php endif; ?>
                <div class="mt-1.5 space-y-1 text-xs text-gray-500">
                  <p class="flex items-center gap-1"><i data-lucide="store" class="w-3.5 h-3.5 shrink-0"></i><span class="truncate"><?= e($product['vendor'] ?: 'Local store') ?></span></p>
                  <?php if (!empty($product['expiry'])): ?>
                    <p class="flex items-center gap-1"><i data-lucide="calendar-clock" class="w-3.5 h-3.5 shrink-0"></i>Best before <span class="font-medium text-gray-700"><?= e($product['expiry']) ?></span></p>
                  <?php endif; ?>
                  <p class="flex items-center gap-1"><i data-lucide="scale" class="w-3.5 h-3.5 shrink-0"></i>Qty: <span class="font-medium text-gray-700"><?= e($product['unit']) ?></span></p>
                </div>
                <div class="mt-2 mb-3">
                  <?php if ((float) ($product['rating'] ?? 0) > 0): ?>
                    <?= stars_html($product['rating']) ?>
                  <?php else: ?>
                    <span class="text-xs text-gray-400">New arrival</span>
                  <?php endif; ?>
                </div>
                <div class="flex items-end justify-between mt-auto mb-3">
                  <div><span class="text-xl font-bold text-gray-900">₹<?= e($product['price']) ?></span><span class="text-xs text-gray-400 ml-1"><?= e($product['unit']) ?></span></div>
                  <?php if ($stock > 0 && $stock < 20): ?>
                    <span class="text-xs font-medium text-amber-600 bg-amber-50 px-2 py-0.5 rounded-full">Only <?= $stock ?> left</span>
                  <?php elseif ($stock >= 20): ?>
                    <span class="text-xs font-medium text-green-600 bg-green-50 px-2 py-0.5 rounded-full">In stock</span>
                  <?php else: ?>
                    <span class="text-xs font-medium text-red-600 bg-red-50 px-2 py-0.5 rounded-full">Out of stock</span>
                  <?php endif; ?>
                </div>
                <?php if ($stock > 0): ?>
                  <form action="cart-action.php" method="post" class="mt-auto" data-ajax-cart>
                    <input type="hidden" name="action" value="add" />
                    <input type="hidden" name="id" value="<?= e($product['id']) ?>" />
                    <input type="hidden" name="redirect" value="index.php#p-<?= (int) $product['id'] ?>" />
                    <button class="w-full inline-flex items-center justify-center gap-1.5 bg-green-600 hover:bg-green-700 disabled:opacity-60 text-white py-2.5 rounded-lg text-sm sm:text-base font-medium transition-colors"><i data-lucide="plus" class="w-4 h-4"></i><span data-cart-label>Add to Cart</span></button>
                  </form>
                <?php else: ?>
                  <button disabled class="w-full bg-gray-100 text-gray-400 py-2.5 rounded-lg font-medium cursor-not-allowed">Unavailable</button>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="bg-gray-50 rounded-2xl border border-dashed border-gray-300 p-12 text-center">
          <i data-lucide="package-search" class="w-12 h-12 text-gray-300 mx-auto mb-3"></i>
          <p class="text-gray-500"><?= $search || $cat ? 'No products match your search.' : 'No products listed yet. Vendors add products from their dashboard.' ?></p>
          <?php if ($search || $cat): ?><a href="index.php#products" class="inline-block mt-4 text-sm text-green-600 font-medium hover:underline">Clear filters</a><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- Footer -->
  <footer class="bg-gray-900 text-white py-12">
    <div class="max-w-7xl mx-auto px-4">
      <div class="grid grid-cols-2 md:grid-cols-4 gap-8">
        <div class="col-span-2 md:col-span-1">
          <div class="flex items-center gap-2.5 mb-4">
            <span class="inline-flex items-center justify-center w-9 h-9 rounded-lg bg-green-600 text-white"><i data-lucide="shopping-basket" class="w-5 h-5"></i></span>
            <span class="font-bold text-lg"><?= e($brand) ?></span>
          </div>
          <p class="text-gray-400 text-sm">Connecting local stores with customers for a better shopping experience.</p>
        </div>
        <div><h4 class="font-semibold mb-4">Quick Links</h4><ul class="space-y-2 text-sm text-gray-400"><li><a href="index.php#stores" class="hover:text-white">Stores</a></li><li><a href="index.php#products" class="hover:text-white">Products</a></li><li><a href="cart.php" class="hover:text-white">Cart</a></li></ul></div>
        <div><h4 class="font-semibold mb-4">For Business</h4><ul class="space-y-2 text-sm text-gray-400"><li><a href="login.php?role=vendor&mode=signup" class="hover:text-white">Register as Vendor</a></li><li><a href="login.php?role=supplier&mode=signup" class="hover:text-white">Become a Supplier</a></li><li><a href="login.php?role=delivery&mode=signup" class="hover:text-white">Delivery Partner</a></li><li><a href="admin-login.php" class="hover:text-white">Admin Login</a></li></ul></div>
        <div><h4 class="font-semibold mb-4">Support</h4><ul class="space-y-2 text-sm text-gray-400"><li>Help Center</li><li>Privacy Policy</li><li>Terms &amp; Conditions</li></ul></div>
      </div>
      <div class="border-t border-gray-800 mt-10 pt-8 text-center text-gray-400 text-sm">© 2026 <?= e($brand) ?>. All rights reserved.</div>
    </div>
  </footer>
</div>

<script id="near-partners-data" type="application/json"><?= json_encode($nearbyPartners, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
// "Near me": with the customer's permission, measure the distance to every shop
// (pinned by the vendor, or looked up from its address) and to verified delivery
// partners, then sort the shop list nearest-first. Nothing is sent to our server.
(function () {
  var btn = document.querySelector('[data-near-me]');
  var status = document.querySelector('[data-near-status]');
  var grid = document.getElementById('store-grid');
  var headerButtons = Array.prototype.slice.call(document.querySelectorAll('[data-header-near-me]'));
  var headerLabels = Array.prototype.slice.call(document.querySelectorAll('[data-header-location-label]'));
  var locationDialog = document.getElementById('location-choice');
  var locationDialogStatus = document.getElementById('location-choice-status');
  var locationUseButtons = Array.prototype.slice.call(document.querySelectorAll('[data-location-use]'));
  var locationDismissButtons = Array.prototype.slice.call(document.querySelectorAll('[data-location-dismiss]'));
  var PARTNERS = [];
  try { PARTNERS = JSON.parse(document.getElementById('near-partners-data').textContent) || []; } catch (e) {}

  function km(a, b) {
    var R = 6371, r = Math.PI / 180, dLat = (b[0] - a[0]) * r, dLng = (b[1] - a[1]) * r;
    var x = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * r) * Math.cos(b[0] * r) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 2 * R * Math.asin(Math.min(1, Math.sqrt(x)));
  }
  function fmt(d) { return d < 1 ? Math.round(d * 1000) + ' m away' : d.toFixed(1) + ' km away'; }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

  // Look up a shop's address once and cache it in the browser (OpenStreetMap, ~1 lookup/sec).
  function geocode(address) {
    if (!address) return Promise.resolve(null);
    var key = 'lkgeo2:' + address;
    try { var c = localStorage.getItem(key); if (c) return Promise.resolve(JSON.parse(c)); } catch (e) {}
    return fetch('https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=in&q=' + encodeURIComponent(address + ', India'))
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d[0]) return null;
        var pt = [parseFloat(d[0].lat), parseFloat(d[0].lon)];
        try { localStorage.setItem(key, JSON.stringify(pt)); } catch (e) {}
        return pt;
      }).catch(function () { return null; });
  }

  function placeCards(me) {
    var cards = Array.prototype.slice.call(document.querySelectorAll('[data-store-card]'));
    var lookups = 0;
    function measure(card, pt) {
      var badge = card.querySelector('[data-distance]');
      if (!pt) { card.dataset.km = '99999'; return; }
      var d = km(me, pt);
      card.dataset.km = String(d);
      if (badge) { badge.textContent = fmt(d); badge.classList.remove('hidden'); }
    }
    function sortGrid() {
      if (!grid) return;
      Array.prototype.slice.call(grid.children)
        .sort(function (a, b) { return parseFloat(a.dataset.km || 99999) - parseFloat(b.dataset.km || 99999); })
        .forEach(function (c) { grid.appendChild(c); });
    }
    var queue = [];
    cards.forEach(function (card) {
      var lat = parseFloat(card.dataset.lat), lng = parseFloat(card.dataset.lng);
      if (!isNaN(lat) && !isNaN(lng)) measure(card, [lat, lng]);
      else queue.push(card);
    });
    sortGrid();
    (function next() {
      var card = queue.shift();
      if (!card || lookups >= 12) { sortGrid(); return; }
      lookups++;
      geocode(card.dataset.geoAddress).then(function (pt) { measure(card, pt); sortGrid(); setTimeout(next, 1100); });
    })();
  }

  function showPartners(me) {
    var box = document.getElementById('near-partners'), g = document.getElementById('near-partners-grid');
    if (!box || !g) return;
    var near = PARTNERS.map(function (p) { return Object.assign({ km: km(me, [p.lat, p.lng]) }, p); })
      .filter(function (p) { return p.km <= 20; })
      .sort(function (a, b) { return a.km - b.km; }).slice(0, 6);
    box.classList.remove('hidden');
    if (!near.length) { g.innerHTML = '<p class="text-sm text-gray-500">No verified delivery partners within 20 km right now — you can still choose Self Pickup.</p>'; return; }
    g.innerHTML = near.map(function (p) {
      var img = p.photo ? '<img src="' + esc(p.photo) + '" alt="" class="w-12 h-12 rounded-full object-cover border" />'
                        : '<div class="w-12 h-12 rounded-full bg-gray-100 flex items-center justify-center text-gray-400 font-bold">' + esc(p.name.charAt(0)) + '</div>';
      return '<div class="bg-white border rounded-xl p-3 flex items-center gap-3">' + img +
        '<div class="min-w-0"><p class="font-semibold text-gray-900 truncate">' + esc(p.name) + ' <span class="text-xs text-green-700">✓ Verified</span></p>' +
        '<p class="text-xs text-gray-500">' + esc(p.vehicle) + (p.rating > 0 ? ' · ★ ' + p.rating.toFixed(1) : '') + ' · about ' + fmt(p.km) + '</p></div></div>';
    }).join('');
  }

  function apply(me) {
    if (status) status.textContent = 'Showing shops nearest to you first.';
    if (btn) btn.innerHTML = '<span>Refresh location</span>';
    headerLabels.forEach(function (label) { label.textContent = 'Current location'; });
    placeCards(me);
    showPartners(me);
  }

  function closeLocationDialog(remember) {
    if (!locationDialog) return;
    locationDialog.classList.add('hidden');
    locationDialog.classList.remove('flex');
    if (remember) {
      try { localStorage.setItem('lk_location_prompt_dismissed', '1'); } catch (e) {}
    }
  }

  function requestLocation() {
    if (!navigator.geolocation) {
      if (status) status.textContent = 'Location is not available in this browser.';
      if (locationDialogStatus) {
        locationDialogStatus.textContent = 'Location is not available in this browser. You can still browse all stores.';
        locationDialogStatus.classList.remove('hidden');
      }
      return;
    }
    if (status) status.textContent = 'Finding your location…';
    if (locationDialogStatus) {
      locationDialogStatus.textContent = 'Waiting for your browser’s location permission…';
      locationDialogStatus.classList.remove('hidden');
    }
    navigator.geolocation.getCurrentPosition(function (p) {
      var me = [p.coords.latitude, p.coords.longitude];
      try {
        localStorage.setItem('lk_customer_location', JSON.stringify({ coordinates: me, selectedAt: Date.now() }));
        localStorage.setItem('lk_location_prompt_dismissed', '1');
      } catch (e) {}
      apply(me);
      if (locationDialogStatus) locationDialogStatus.textContent = 'Location selected. Nearby shops are now shown first.';
      closeLocationDialog(true);
    }, function () {
      if (status) status.textContent = 'Location permission was denied. You can still browse all shops below.';
      if (locationDialogStatus) {
        locationDialogStatus.textContent = 'Location was not shared. You can browse all stores without it.';
        locationDialogStatus.classList.remove('hidden');
      }
      headerLabels.forEach(function (label) { label.textContent = 'Choose location'; });
    }, { enableHighAccuracy: false, timeout: 15000, maximumAge: 600000 });
  }

  headerButtons.forEach(function (headerBtn) {
    headerBtn.addEventListener('click', function () {
      var stores = document.getElementById('stores');
      if (stores) stores.scrollIntoView({ behavior: 'smooth', block: 'start' });
      requestLocation();
    });
  });

  if (btn) btn.addEventListener('click', requestLocation);

  locationUseButtons.forEach(function (button) {
    button.addEventListener('click', requestLocation);
  });
  locationDismissButtons.forEach(function (button) {
    button.addEventListener('click', function () { closeLocationDialog(true); });
  });
  if (locationDialog) {
    locationDialog.addEventListener('click', function (event) {
      if (event.target === locationDialog) closeLocationDialog(true);
    });
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && !locationDialog.classList.contains('hidden')) closeLocationDialog(true);
    });
  }

  // Re-use a location the customer explicitly shared with this browser.
  try {
    var saved = JSON.parse(localStorage.getItem('lk_customer_location') || 'null');
    if (saved && saved.coordinates && Date.now() - saved.selectedAt < 12 * 3600 * 1000) {
      apply(saved.coordinates);
    } else {
      var legacy = JSON.parse(localStorage.getItem('lk_loc') || 'null');
      if (legacy && legacy.pt && Date.now() - legacy.t < 12 * 3600 * 1000) apply(legacy.pt);
    }
  } catch (e) {}

  if (locationDialog) {
    var hasLoginPrompt = locationDialog.getAttribute('data-show-on-login') === 'true';
    var dismissed = false, hasSavedLocation = false;
    try {
      dismissed = localStorage.getItem('lk_location_prompt_dismissed') === '1';
      hasSavedLocation = !!localStorage.getItem('lk_customer_location') || !!localStorage.getItem('lk_loc');
    } catch (e) {}
    if ((hasLoginPrompt && !hasSavedLocation) || (!dismissed && !hasSavedLocation)) {
      locationDialog.classList.remove('hidden');
      locationDialog.classList.add('flex');
      var closeButton = locationDialog.querySelector('[data-location-dismiss]');
      if (closeButton) closeButton.focus();
    }
  }
})();
</script>
<?php require __DIR__ . '/partials/foot.php'; ?>
