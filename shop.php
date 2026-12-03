<?php
require_once __DIR__ . '/includes/init.php';

$vendors = vendors_list();
$storeParam = $_GET['store'] ?? '';
$storeId = is_scalar($storeParam) && preg_match('/^[1-9][0-9]*$/', (string) $storeParam)
  ? (int) $storeParam
  : 0;
$store = $storeId > 0 ? find_by_id($vendors, $storeId) : null;
$searchParam = $_GET['q'] ?? '';
$categoryParam = $_GET['cat'] ?? '';
$search = is_scalar($searchParam) ? trim((string) $searchParam) : '';
$category = is_scalar($categoryParam) ? trim((string) $categoryParam) : '';
$brand = brand_name();
$cartCount = cart_total_items();
$categories = $CATEGORIES ?? [];

if (!$store) {
  http_response_code(404);
  $page_title = 'Store not found · ' . $brand;
  $products = [];
} else {
  $page_title = $store['name'] . ' · ' . $brand;
  $products = array_values(array_filter(products(), static function (array $product) use ($store, $search, $category): bool {
    if ((string) ($product['vendor'] ?? '') !== (string) ($store['name'] ?? '')) return false;
    if ($category !== '' && strcasecmp((string) ($product['category'] ?? ''), $category) !== 0) return false;
    if ($search === '') return true;

    $query = mb_strtolower($search);
    return str_contains(mb_strtolower((string) ($product['name'] ?? '')), $query)
      || str_contains(mb_strtolower((string) ($product['category'] ?? '')), $query);
  }));
}

function shop_stars_html($rating): string {
  $html = '<span class="inline-flex items-center gap-0.5" aria-label="Rated ' . e(number_format((float) $rating, 1)) . ' out of 5">';
  for ($i = 1; $i <= 5; $i++) {
    $class = $i <= round((float) $rating) ? 'text-amber-400 fill-amber-400' : 'text-stone-300';
    $html .= '<i data-lucide="star" class="h-3.5 w-3.5 ' . $class . '"></i>';
  }
  return $html . '</span>';
}

require __DIR__ . '/partials/head.php';
?>
<div class="min-h-screen bg-[#f7f6ef]">
  <header class="sticky top-0 z-50 border-b border-stone-200 bg-white">
    <div class="mx-auto flex min-h-16 max-w-7xl items-center justify-between gap-3 px-3 sm:px-4">
      <a href="index.php#stores" class="inline-flex min-w-0 items-center gap-2 rounded-lg text-stone-700 hover:text-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-700">
        <i data-lucide="arrow-left" class="h-5 w-5 shrink-0"></i>
        <span class="truncate text-sm font-semibold sm:text-base">All stores</span>
      </a>
      <a href="index.php" class="hidden min-w-0 items-center gap-2 sm:inline-flex" aria-label="<?= e($brand) ?> home">
        <span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-emerald-700 text-white"><i data-lucide="shopping-basket" class="h-5 w-5"></i></span>
        <span class="truncate font-extrabold tracking-tight text-stone-900"><?= e($brand) ?></span>
      </a>
      <a href="cart.php" class="relative inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-lg bg-emerald-700 px-3 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700">
        <i data-lucide="shopping-bag" class="h-4 w-4"></i><span>Cart</span>
        <span data-cart-count class="<?= $cartCount > 0 ? '' : 'hidden ' ?>absolute -right-2 -top-2 flex h-5 min-w-5 items-center justify-center rounded-full bg-amber-500 px-1 text-xs font-bold text-white ring-2 ring-white"><?= $cartCount ?></span>
      </a>
    </div>
  </header>

  <main class="mx-auto max-w-7xl px-4 pb-12 pt-5 sm:pt-8">
    <?php if (!$store): ?>
      <section class="mx-auto max-w-xl rounded-2xl border border-stone-200 bg-white px-5 py-12 text-center shadow-sm sm:px-10" aria-labelledby="store-error-title">
        <span class="mx-auto inline-flex h-14 w-14 items-center justify-center rounded-2xl bg-amber-50 text-amber-700"><i data-lucide="store" class="h-7 w-7"></i></span>
        <p class="mt-5 text-xs font-bold uppercase tracking-[0.16em] text-emerald-800">Store unavailable</p>
        <h1 id="store-error-title" class="mt-2 text-2xl font-extrabold text-stone-900">We couldn’t find that store</h1>
        <p class="mt-2 text-sm leading-relaxed text-stone-600">It may have moved or is no longer listed. Browse nearby stores to find another local shop.</p>
        <a href="index.php#stores" class="mt-6 inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-emerald-800 px-5 py-3 text-sm font-semibold text-white hover:bg-emerald-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-800"><i data-lucide="arrow-left" class="h-4 w-4"></i>Browse all stores</a>
      </section>
    <?php else: ?>
      <?php
        $storeAddress = trim((string) ($store['address'] ?? ''));
        if ($storeAddress === '') $storeAddress = trim((string) ($store['city'] ?? '')) ?: 'Local neighbourhood store';
      ?>
      <nav class="mb-4 text-sm text-stone-600" aria-label="Breadcrumb">
        <a href="index.php#stores" class="hover:text-emerald-800 hover:underline">Stores</a>
        <span class="mx-1.5 text-stone-400" aria-hidden="true">/</span>
        <span class="font-medium text-stone-900"><?= e($store['name']) ?></span>
      </nav>

      <section class="overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-sm">
        <div class="grid md:grid-cols-[minmax(0,1.15fr)_minmax(18rem,0.85fr)]">
          <div class="relative min-h-52 bg-stone-200 sm:min-h-64 md:min-h-72">
            <?php if (!empty($store['image'])): ?>
              <img src="<?= e($store['image']) ?>" alt="<?= e($store['name']) ?>" class="absolute inset-0 h-full w-full object-cover" />
            <?php else: ?>
              <div class="absolute inset-0 flex items-center justify-center bg-emerald-50 text-emerald-800"><i data-lucide="store" class="h-16 w-16"></i></div>
            <?php endif; ?>
            <div class="absolute inset-0 bg-gradient-to-t from-stone-950/55 via-transparent to-transparent"></div>
            <div class="absolute bottom-4 left-4 flex flex-wrap gap-2 sm:bottom-5 sm:left-6">
              <?php if (!empty($store['verified'])): ?><span class="inline-flex items-center gap-1 rounded-full bg-white px-2.5 py-1 text-xs font-semibold text-emerald-800 shadow-sm"><i data-lucide="badge-check" class="h-3.5 w-3.5"></i>Verified store</span><?php endif; ?>
              <?php if (!empty($store['hygiene_verified'])): ?><span class="inline-flex items-center gap-1 rounded-full bg-teal-700 px-2.5 py-1 text-xs font-semibold text-white shadow-sm"><i data-lucide="shield-check" class="h-3.5 w-3.5"></i>Hygiene certified</span><?php endif; ?>
            </div>
          </div>
          <div class="flex flex-col justify-center p-5 sm:p-7 md:p-8">
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-800">Your neighbourhood store</p>
            <h1 class="mt-2 break-words text-2xl font-extrabold leading-tight text-stone-900 sm:text-3xl"><?= e($store['name']) ?></h1>
            <p class="mt-3 flex items-start gap-2 text-sm leading-relaxed text-stone-600">
              <i data-lucide="map-pin" class="mt-0.5 h-4 w-4 shrink-0 text-emerald-800"></i><span><?= e($storeAddress) ?></span>
            </p>
            <?php if (!empty($store['deliveryTime'])): ?>
              <p class="mt-2 flex items-center gap-2 text-sm text-stone-600"><i data-lucide="clock" class="h-4 w-4 text-emerald-800"></i><?= e($store['deliveryTime']) ?> delivery</p>
            <?php endif; ?>
            <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-stone-100 pt-4">
              <?php if ((float) ($store['rating'] ?? 0) > 0): ?><span class="inline-flex items-center gap-1.5"><?= shop_stars_html($store['rating']) ?><span class="text-sm font-bold text-stone-900"><?= e(number_format((float) $store['rating'], 1)) ?></span></span><?php endif; ?>
              <span class="text-sm text-stone-600"><strong class="text-stone-900"><?= count($products) ?></strong> item<?= count($products) === 1 ? '' : 's' ?><?= $search !== '' || $category !== '' ? ' matching' : '' ?></span>
            </div>
          </div>
        </div>
      </section>

      <section id="products" class="scroll-mt-24 pt-7 sm:pt-9" aria-labelledby="products-heading">
        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-800">Shop local</p>
            <h2 id="products-heading" class="mt-1 text-2xl font-extrabold text-stone-900">Products from <?= e($store['name']) ?></h2>
            <p class="mt-1 text-sm text-stone-600">Every item below is listed by this store.</p>
          </div>
          <form action="shop.php#products" method="get" class="flex min-h-11 w-full items-center gap-2 rounded-xl border border-stone-200 bg-white px-3 sm:w-80">
            <input type="hidden" name="store" value="<?= (int) $store['id'] ?>" />
            <?php if ($category !== ''): ?><input type="hidden" name="cat" value="<?= e($category) ?>" /><?php endif; ?>
            <i data-lucide="search" class="h-4 w-4 shrink-0 text-stone-500"></i>
            <input name="q" value="<?= e($search) ?>" placeholder="Search this store" aria-label="Search products in this store" class="h-11 min-w-0 flex-1 border-0 bg-transparent text-sm text-stone-900 outline-none placeholder:text-stone-500" />
            <button type="submit" class="text-sm font-semibold text-emerald-800 hover:text-emerald-950">Search</button>
          </form>
        </div>

        <?php if ($categories): ?>
          <nav class="store-category-rail mb-5 flex gap-2 overflow-x-auto pb-2" aria-label="Filter this store by category">
            <?php
              $allHref = 'shop.php?store=' . (int) $store['id'] . ($search !== '' ? '&q=' . urlencode($search) : '') . '#products';
            ?>
            <a href="<?= e($allHref) ?>" <?= $category === '' ? 'aria-current="page"' : '' ?> class="shrink-0 rounded-full border px-4 py-2 text-sm font-semibold transition-colors <?= $category === '' ? 'border-emerald-800 bg-emerald-800 text-white' : 'border-stone-200 bg-white text-stone-700 hover:border-emerald-500 hover:text-emerald-900' ?>">All items</a>
            <?php foreach ($categories as $itemCategory): ?>
              <?php $categoryHref = 'shop.php?store=' . (int) $store['id'] . '&cat=' . urlencode($itemCategory['name']) . ($search !== '' ? '&q=' . urlencode($search) : '') . '#products'; ?>
              <a href="<?= e($categoryHref) ?>" <?= strcasecmp($category, $itemCategory['name']) === 0 ? 'aria-current="page"' : '' ?> class="shrink-0 rounded-full border px-4 py-2 text-sm font-semibold transition-colors <?= strcasecmp($category, $itemCategory['name']) === 0 ? 'border-emerald-800 bg-emerald-800 text-white' : 'border-stone-200 bg-white text-stone-700 hover:border-emerald-500 hover:text-emerald-900' ?>"><?= e($itemCategory['name']) ?></a>
            <?php endforeach; ?>
          </nav>
        <?php endif; ?>

        <?php if ($products): ?>
          <div class="store-product-grid grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 lg:grid-cols-4">
            <?php foreach ($products as $product): $stock = (int) ($product['stock'] ?? 0); ?>
              <article id="p-<?= (int) $product['id'] ?>" class="group flex scroll-mt-24 flex-col overflow-hidden rounded-xl border border-stone-200 bg-white transition-shadow hover:shadow-lg">
                <div class="relative aspect-[4/3] overflow-hidden bg-stone-100">
                  <?php if (!empty($product['image'])): ?><img src="<?= e($product['image']) ?>" alt="<?= e($product['name']) ?>" loading="lazy" class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105" /><?php else: ?><div class="flex h-full items-center justify-center text-stone-400"><i data-lucide="package" class="h-10 w-10"></i></div><?php endif; ?>
                  <span class="absolute left-2 top-2 rounded-full bg-white/95 px-2 py-0.5 text-xs font-medium text-stone-700 shadow-sm"><?= e($product['category']) ?></span>
                  <?php if (!empty($product['hygiene_verified'])): ?><span aria-label="Hygiene verified" title="Hygiene verified" class="absolute right-2 top-2 inline-flex items-center gap-1 rounded-full bg-teal-700 px-1.5 py-0.5 text-[10px] font-semibold text-white sm:px-2 sm:text-xs"><i data-lucide="shield-check" class="h-3 w-3"></i><span class="sr-only sm:not-sr-only">Hygiene</span></span><?php endif; ?>
                  <?php if ($stock <= 0): ?><div class="absolute inset-0 flex items-center justify-center bg-white/65"><span class="rounded-full bg-stone-900 px-3 py-1 text-xs font-semibold text-white">Out of stock</span></div><?php endif; ?>
                </div>
                <div class="flex flex-1 flex-col p-3 sm:p-4">
                  <h3 class="line-clamp-1 font-semibold leading-snug text-stone-900" title="<?= e($product['name']) ?>"><?= e($product['name']) ?></h3>
                  <?php if (!empty($product['brand'])): ?><p class="mt-0.5 text-xs text-stone-600">by <span class="font-medium text-stone-800"><?= e($product['brand']) ?></span></p><?php endif; ?>
                  <div class="mt-2 space-y-1 text-xs text-stone-600">
                    <?php if (!empty($product['expiry'])): ?><p class="flex items-center gap-1"><i data-lucide="calendar-clock" class="h-3.5 w-3.5 shrink-0"></i>Best before <?= e($product['expiry']) ?></p><?php endif; ?>
                    <p class="flex items-center gap-1"><i data-lucide="scale" class="h-3.5 w-3.5 shrink-0"></i>Qty: <span class="font-medium text-stone-800"><?= e($product['unit']) ?></span></p>
                  </div>
                  <div class="mt-2 mb-3"><?php if ((float) ($product['rating'] ?? 0) > 0): ?><?= shop_stars_html($product['rating']) ?><?php else: ?><span class="text-xs text-stone-500">New arrival</span><?php endif; ?></div>
                  <div class="mb-3 mt-auto flex items-end justify-between gap-1">
                    <div class="min-w-0"><span class="text-lg font-bold text-stone-900 sm:text-xl">₹<?= e($product['price']) ?></span><span class="ml-1 text-xs text-stone-500"><?= e($product['unit']) ?></span></div>
                    <?php if ($stock > 0 && $stock < 20): ?><span class="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-medium text-amber-700 sm:text-xs">Only <?= $stock ?> left</span><?php elseif ($stock >= 20): ?><span class="shrink-0 rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-800 sm:text-xs">In stock</span><?php else: ?><span class="shrink-0 rounded-full bg-red-50 px-2 py-0.5 text-[10px] font-medium text-red-700 sm:text-xs">Unavailable</span><?php endif; ?>
                  </div>
                  <?php if ($stock > 0): ?>
                    <form action="cart-action.php" method="post" class="mt-auto" data-ajax-cart>
                      <input type="hidden" name="action" value="add" />
                      <input type="hidden" name="id" value="<?= (int) $product['id'] ?>" />
                      <input type="hidden" name="redirect" value="shop.php?store=<?= (int) $store['id'] ?>#p-<?= (int) $product['id'] ?>" />
                      <button type="submit" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg bg-emerald-700 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-700 disabled:opacity-60"><i data-lucide="plus" class="h-4 w-4"></i><span data-cart-label>Add to Cart</span></button>
                    </form>
                  <?php else: ?>
                    <button type="button" disabled class="w-full cursor-not-allowed rounded-lg bg-stone-100 py-2.5 text-sm font-medium text-stone-400">Unavailable</button>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="rounded-2xl border border-dashed border-stone-300 bg-white px-5 py-12 text-center sm:px-10">
            <span class="mx-auto inline-flex h-12 w-12 items-center justify-center rounded-xl bg-stone-100 text-stone-500"><i data-lucide="package-search" class="h-6 w-6"></i></span>
            <h3 class="mt-4 text-lg font-bold text-stone-900"><?= $search !== '' || $category !== '' ? 'No matching products' : 'This store hasn’t listed products yet' ?></h3>
            <p class="mt-1 text-sm text-stone-600"><?= $search !== '' || $category !== '' ? 'Try another search or clear the selected category.' : 'Check back later, or explore another neighbourhood store.' ?></p>
            <?php if ($search !== '' || $category !== ''): ?>
              <a href="shop.php?store=<?= (int) $store['id'] ?>#products" class="mt-5 inline-flex min-h-10 items-center justify-center rounded-lg border border-stone-300 px-4 py-2 text-sm font-semibold text-stone-700 hover:bg-stone-50">Clear filters</a>
            <?php else: ?>
              <a href="index.php#stores" class="mt-5 inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">Explore other stores<i data-lucide="arrow-right" class="h-4 w-4"></i></a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </main>
</div>
<style>
  @media (max-width: 359px) {
    .store-product-grid { grid-template-columns: minmax(0, 1fr); }
  }
  .store-category-rail { scrollbar-width: thin; scrollbar-color: #047857 #e7e5e4; }
  .store-category-rail::-webkit-scrollbar { height: 4px; }
  .store-category-rail::-webkit-scrollbar-track { background: #e7e5e4; border-radius: 999px; }
  .store-category-rail::-webkit-scrollbar-thumb { background: #047857; border-radius: 999px; }
</style>
<?php require __DIR__ . '/partials/foot.php'; ?>
