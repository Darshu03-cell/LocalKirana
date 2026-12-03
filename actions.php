<?php
// Central action dispatcher. Every mutating button posts here with a `do` field;
// we mutate the session store, set a flash message, then redirect back (PRG).
require_once __DIR__ . '/includes/init.php';

$do = $_POST['do'] ?? $_GET['do'] ?? '';
$user = current_user();

/** Stop unless the signed-in user has one of these roles (each role only reaches its own features). */
function deny_unless(?array $user, array $roles): void {
  if (!$user || !in_array($user['role'] ?? '', $roles, true)) {
    set_flash('Please sign in with the right account to do that.', 'error');
    header('Location: login.php');
    exit;
  }
}

/** Stop with an error message (used when a record isn't the user's own). */
function deny_with(string $message, string $to): void {
  set_flash($message, 'error');
  header('Location: ' . $to);
  exit;
}

/** May this user edit/delete this product? Vendors: only their own shop's; admins: any. */
function can_manage_product(array $user, int $productId): bool {
  if (($user['role'] ?? '') === 'admin') return true;
  $p = db_row("SELECT vendor FROM products WHERE id = :id", [':id' => $productId]);
  return $p && ($user['role'] ?? '') === 'vendor' && $p['vendor'] === ($user['shopName'] ?? '');
}

switch ($do) {

  /* ------------------------------- customer ------------------------------- */
  case 'checkout':
    if (!$user) {
      set_flash('Please sign in to place your order.', 'error');
      header('Location: login.php?role=customer');
      exit;
    }
    if (!profile_complete($user)) {
      set_flash('Please add your delivery address before checking out.', 'error');
      header('Location: profile.php');
      exit;
    }
    $allowed = ['Cash on Delivery', 'UPI', 'Card', 'Net Banking', 'Wallet'];
    $payment = in_array($_POST['payment'] ?? '', $allowed, true) ? $_POST['payment'] : 'Cash on Delivery';

    $deliveryOption = trim((string) ($_POST['delivery_option'] ?? ''));
    if (!in_array($deliveryOption, ['Self Pickup', 'Home Delivery', 'Centralized Pickup'], true)) {
      $deliveryOption = 'Self Pickup';
    }
    // Centralized Pickup carries a flat handling fee (set by the admin).
    $pickupFee = $deliveryOption === 'Centralized Pickup' ? (int) pickup_center()['fee'] : 0;

    // Home Delivery must name a real, active delivery partner.
    $partner = null;
    if ($deliveryOption === 'Home Delivery') {
      $pid = (int) ($_POST['delivery_partner_id'] ?? 0);
      $partner = delivery_partner_find($pid);
      // Only active, ID-verified partners may be assigned.
      if ($partner && (!partner_is_verified($partner) || ($partner['status'] ?? '') !== 'Active')) $partner = null;
      if (!$partner) {
        set_flash('Please choose a delivery partner for Home Delivery.', 'error');
        header('Location: checkout.php');
        exit;
      }
    }

    // Apply a selected offer (re-validated here — never trust the amount from the form).
    $subtotal = cart_total_price();
    $discount = 0; $offerCode = '';
    $offerId  = (int) ($_POST['offer_id'] ?? 0);
    if ($offerId) {
      $offer     = offer_find($offerId);
      $isActive  = $offer && in_array((int) $offer['id'], array_map('intval', array_column(active_offers(), 'id')), true);
      $amount    = ($offer && $isActive) ? offer_discount_amount($offer, $subtotal) : 0;
      if ($amount > 0) {
        $discount  = $amount;
        $offerCode = trim($offer['code'] ?? '') !== '' ? $offer['code'] : ($offer['title'] ?? '');
      } elseif ($offer) {
        set_flash('That offer can\'t be applied to this order. Please review your cart.', 'error');
        header('Location: checkout.php');
        exit;
      }
    }

    $payable = max(0, $subtotal - $discount) + $pickupFee;

    // Online (prepaid) payment goes through the Razorpay window — but ONLY when
    // keys are configured and there is a non-zero amount to charge. We defer
    // creating the order until payment is verified, so no unpaid phantom orders
    // are ever recorded. Everything else (Cash on Delivery, or online when keys
    // aren't set up yet) places the order immediately, exactly as before.
    if (is_online_payment($payment) && razorpay_enabled() && $payable > 0) {
      $rzp = razorpay_create_order($payable, 'rcpt_' . substr(bin2hex(random_bytes(6)), 0, 20), [
        'customer' => $user['email'] ?? '',
        'method'   => $payment,
      ]);
      if (!$rzp) {
        set_flash('Could not start online payment right now. Please try again, or choose Cash on Delivery.', 'error');
        header('Location: checkout.php');
        exit;
      }
      // Stash the validated checkout context; the order is created on success.
      $_SESSION['pending_order'] = [
        'rzp_order_id'   => $rzp['id'],
        'amount'         => $payable,
        'payment'        => $payment,
        'deliveryOption' => $deliveryOption,
        'partner_id'     => (int) ($partner['id'] ?? 0),
        'discount'       => $discount,
        'offerCode'      => $offerCode,
        'pickupFee'      => $pickupFee,
        'created_at'     => time(),
      ];
      header('Location: pay.php');
      exit;
    }

    $num = place_order($user, $payment, $deliveryOption, $discount, $offerCode, $partner, $pickupFee);
    if ($num) {
      $savedMsg = $discount > 0 ? " You saved ₹$discount." : '';
      set_flash("Order $num confirmed! Payment: $payment. $deliveryOption.$savedMsg You can track it here.", 'success');
      header('Location: orders.php?paid=' . urlencode($num));
    } else {
      set_flash('Your cart is empty.', 'error');
      header('Location: cart.php');
    }
    exit;

  case 'razorpay_verify':
    // Razorpay redirects/posts back here after the customer pays. We verify the
    // signature server-side (proof the payment is real) BEFORE creating the order.
    if (!$user || ($user['role'] ?? '') !== 'customer') {
      header('Location: login.php?role=customer');
      exit;
    }
    $pending = $_SESSION['pending_order'] ?? null;
    if (!$pending || empty($pending['rzp_order_id'])) {
      set_flash('Your payment session expired. Please try again.', 'error');
      header('Location: checkout.php');
      exit;
    }
    $rzpOrderId   = (string) ($_POST['razorpay_order_id'] ?? '');
    $rzpPaymentId = (string) ($_POST['razorpay_payment_id'] ?? '');
    $rzpSignature = (string) ($_POST['razorpay_signature'] ?? '');

    if ($rzpOrderId !== $pending['rzp_order_id']
        || !razorpay_verify_signature($rzpOrderId, $rzpPaymentId, $rzpSignature)) {
      unset($_SESSION['pending_order']);
      set_flash('Payment could not be verified. You were not charged. Please try again.', 'error');
      header('Location: checkout.php');
      exit;
    }

    // Verified — create the order now, re-validating the delivery partner.
    $partner = $pending['partner_id']
      ? db_row("SELECT * FROM delivery_partners WHERE id = :id", [':id' => $pending['partner_id']])
      : null;
    $num = place_order($user, $pending['payment'], $pending['deliveryOption'],
                       (int) $pending['discount'], (string) $pending['offerCode'], $partner, (int) ($pending['pickupFee'] ?? 0));
    unset($_SESSION['pending_order']);
    if ($num) {
      order_set_payment_ref($num, $rzpPaymentId);
      $saved = (int) $pending['discount'] > 0 ? ' You saved ₹' . (int) $pending['discount'] . '.' : '';
      set_flash("Payment successful! Order $num confirmed." . $saved . " You can track it here.", 'success');
      header('Location: orders.php?paid=' . urlencode($num));
    } else {
      set_flash('Your cart is empty.', 'error');
      header('Location: cart.php');
    }
    exit;

  case 'order_cancel':
    if (!$user || ($user['role'] ?? '') !== 'customer') { header('Location: login.php'); exit; }
    $ok = order_cancel($_POST['id'] ?? '', $user['email'] ?? '');
    set_flash($ok ? ('Order ' . ($_POST['id'] ?? '') . ' cancelled.') : 'This order can no longer be cancelled.', 'error');
    header('Location: orders.php');
    exit;

  case 'return_request':
    if (!$user || ($user['role'] ?? '') !== 'customer') { header('Location: login.php'); exit; }
    // Customer return requests are switched off (the option is hidden in My Orders).
    // Delete this line to turn them back on — the rest of the flow still works.
    deny_with('Return requests are not available. Please contact the store directly.', 'orders.php');
    $orderId = $_POST['id'] ?? '';
    $order = db_row("SELECT * FROM orders WHERE id = :id", [':id' => $orderId]);
    // The order must exist, belong to this customer, and be delivered.
    if (!$order || strtolower($order['customerEmail'] ?? '') !== strtolower($user['email'] ?? '')) {
      set_flash('Order not found.', 'error');
      header('Location: orders.php'); exit;
    }
    if (($order['status'] ?? '') !== 'Delivered') {
      set_flash('Returns can only be requested for delivered orders.', 'error');
      header('Location: orders.php'); exit;
    }
    $item   = trim($_POST['item'] ?? '');
    $reason = trim($_POST['reason'] ?? '');
    // If the order has itemised lines, the chosen item must be one of them.
    // Older orders may have no recorded line items — accept a free-text item then.
    $valid  = array_column(order_items($orderId), 'name');
    if ($item === '' || $reason === '' || ($valid && !in_array($item, $valid, true))) {
      set_flash('Please choose an item and tell us why you want to return it.', 'error');
      header('Location: orders.php'); exit;
    }
    return_request_create([
      'orderId'       => $orderId,
      'customerName'  => $user['name'] ?? '',
      'customerEmail' => $user['email'] ?? '',
      'item'          => $item,
      'quantity'      => max(1, (int) ($_POST['quantity'] ?? 1)),
      'reason'        => $reason,
    ]);
    set_flash('Return request submitted for ' . $orderId . '. We will review it shortly.');
    header('Location: orders.php');
    exit;

  case 'profile_save':
    if (!$user || ($user['role'] ?? '') !== 'customer') { header('Location: login.php'); exit; }
    $profileFields = $_POST;
    if (!empty($user['phone_auth'])) $profileFields['phone'] = $user['phone'] ?? '';
    account_update_profile($user['email'] ?? '', $profileFields);
    foreach (['name', 'phone', 'address', 'city', 'pincode'] as $k) {
      $_SESSION['user'][$k] = $k === 'phone' && !empty($user['phone_auth'])
        ? ($user['phone'] ?? '')
        : trim($_POST[$k] ?? ($user[$k] ?? ''));
    }
    set_flash('Profile saved.');
    header('Location: ' . safe_redirect('profile.php'));
    exit;

  case 'toggle_favorite':
    if (!$user || ($user['role'] ?? '') !== 'customer') { header('Location: login.php?role=customer'); exit; }
    $vid = (int) ($_POST['vendor_id'] ?? 0);
    $nowFav = favorite_store_toggle($user['email'] ?? '', $vid);
    set_flash($nowFav ? 'Added to your Regular / Family Stores.' : 'Removed from your Regular / Family Stores.',
              $nowFav ? 'success' : 'error');
    header('Location: ' . safe_redirect('index.php#stores'));
    exit;

  case 'notifications_read':
    if (!$user) { header('Location: login.php'); exit; }
    notifications_mark_all_read($user['role'] ?? '', $user['email'] ?? '');
    header('Location: ' . safe_redirect('index.php'));
    exit;

  /* -------------------------------- vendor -------------------------------- */
  case 'product_add':
    if (!$user || ($user['role'] ?? '') !== 'vendor') { header('Location: login.php'); exit; }
    $data = $_POST;
    $sourceId = (int) ($_POST['source_id'] ?? 0);
    if ($sourceId) {
      $source = find_by_id(catalog_products(), $sourceId);
      if ($source) {
        $data = array_merge([
          'name'     => $source['name'],
          'category' => $source['category'],
          'price'    => $source['price'],
          'unit'     => $source['unit'],
          'image'    => $source['image'],
        ], $data);
      }
    }
    $data['vendor'] = $user['shopName'] ?? '';
    $img  = save_uploaded_image('image_file');
    if ($img) $data['image'] = $img;
    product_add($data);
    $warn = upload_attempted('image_file') && !$img;
    set_flash('Product "' . ($_POST['name'] ?: 'New Product') . '" added.' . ($warn ? ' Image skipped — use a JPG/PNG/WebP/GIF under 3 MB.' : ''), $warn ? 'error' : 'success');
    header('Location: ' . safe_redirect('vendor.php?tab=products'));
    exit;

  case 'product_update':
    deny_unless($user, ['vendor', 'admin']);
    if (!can_manage_product($user, (int) ($_POST['id'] ?? 0))) deny_with('You can only edit your own products.', 'vendor.php?tab=products');
    $data = $_POST;
    if (($user['role'] ?? '') === 'vendor') unset($data['vendor']);
    $img  = save_uploaded_image('image_file');
    if ($img) $data['image'] = $img;
    product_update((int)$_POST['id'], $data);
    $warn = upload_attempted('image_file') && !$img;
    set_flash('Product updated.' . ($warn ? ' New image skipped — use a JPG/PNG/WebP/GIF under 3 MB.' : ''), $warn ? 'error' : 'success');
    header('Location: ' . safe_redirect('vendor.php?tab=products'));
    exit;

  case 'product_delete':
    deny_unless($user, ['vendor', 'admin']);
    if (!can_manage_product($user, (int) ($_POST['id'] ?? 0))) deny_with('You can only delete your own products.', 'vendor.php?tab=products');
    product_delete((int)$_POST['id']);
    set_flash('Product deleted.', 'error');
    header('Location: ' . safe_redirect('vendor.php?tab=products'));
    exit;

  case 'restock_request':
    if (!$user || ($user['role'] ?? '') !== 'vendor') { header('Location: login.php'); exit; }
    $shop    = $user['shopName'] ?? '';
    $product = find_by_id(products(), (int) ($_POST['id'] ?? 0));
    if ($product && ($product['vendor'] ?? '') === $shop) {
      $qty = 50; // one restock batch
      supplier_request_add($shop, $product['name'], $qty, (int) $product['price'] * $qty);
      set_flash('Restock request for "' . $product['name'] . '" sent to suppliers.');
    } else {
      set_flash('Could not send restock request.', 'error');
    }
    header('Location: ' . safe_redirect('vendor.php?tab=dashboard'));
    exit;

  case 'order_status':
    deny_unless($user, ['vendor', 'admin', 'superadmin']);
    $oid    = (string) ($_POST['id'] ?? '');
    $status = (string) ($_POST['status'] ?? '');
    if (!in_array($status, ['Pending', 'Processing', 'In Transit', 'Delivered'], true)) deny_with('Unknown order status.', safe_redirect('vendor.php?tab=orders'));
    // A vendor may only move orders that include their own shop's items.
    if (($user['role'] ?? '') === 'vendor'
        && !in_array($oid, array_column(vendor_orders($user['shopName'] ?? ''), 'id'), true)) {
      deny_with('That order is not from your store.', 'vendor.php?tab=orders');
    }
    $o = db_row("SELECT deliveryOption FROM orders WHERE id = :id", [':id' => $oid]);
    if (!$o) deny_with('Order not found.', safe_redirect('vendor.php?tab=orders'));
    order_set_status($oid, $status);
    set_flash('Order ' . $oid . ' marked ' . order_status_label($status, (string) ($o['deliveryOption'] ?? '')) . '.');
    header('Location: ' . safe_redirect('vendor.php?tab=orders'));
    exit;

  case 'payment_status':
    if (!$user || !in_array($user['role'] ?? '', ['superadmin', 'admin'], true)) { header('Location: login.php'); exit; }
    order_set_payment_status($_POST['id'] ?? '', $_POST['status'] ?? 'Unpaid');
    set_flash('Order ' . ($_POST['id'] ?? '') . ' marked ' . ($_POST['status'] ?? '') . '.');
    header('Location: ' . safe_redirect('superadmin.php?tab=orders'));
    exit;

  case 'return_status':
    if (!$user || !in_array($user['role'] ?? '', ['superadmin', 'admin'], true)) { header('Location: login.php'); exit; }
    $status = $_POST['status'] ?? '';
    return_request_set_status((int) ($_POST['id'] ?? 0), $status);
    set_flash('Return request marked ' . $status . '.', $status === 'Rejected' ? 'error' : 'success');
    header('Location: ' . safe_redirect('superadmin.php?tab=returns'));
    exit;

  case 'settings_save':
    if ($user && ($user['role'] ?? '') === 'vendor') {
      $name     = $_POST['name']  ?: $user['name'];
      $phone    = $_POST['phone'] ?? ($user['phone'] ?? '');
      $shopName = $_POST['shopName'] ?: ($user['shopName'] ?? '');
      vendor_settings_update($user['email'] ?? '', $name, $phone, $shopName);
      vendor_location_update($user['email'] ?? '', $_POST['address'] ?? '', $_POST['city'] ?? '', $_POST['lat'] ?? null, $_POST['lng'] ?? null);
      // Reflect immediately in the current session.
      $_SESSION['user']['name']     = $name;
      $_SESSION['user']['phone']    = $phone;
      $_SESSION['user']['shopName'] = $shopName;
    }
    set_flash('Settings saved.');
    header('Location: ' . safe_redirect('vendor.php?tab=settings'));
    exit;

  /* --------------------------------- admin -------------------------------- */
  case 'approval':
    deny_unless($user, ['admin']);
    approval_resolve((int)$_POST['id']);
    set_flash(($_POST['decision'] === 'approve' ? 'Approved: ' : 'Rejected: ') . $_POST['name'],
              $_POST['decision'] === 'approve' ? 'success' : 'error');
    header('Location: ' . safe_redirect('admin.php'));
    exit;

  case 'vendor_add':
    deny_unless($user, ['admin']);
    vendor_add($_POST);
    $msg = 'Vendor "' . ($_POST['name'] ?: 'New Vendor') . '" added.';
    if (!empty($_POST['email']) && !empty($_POST['password'])) {
      $msg .= ' They can now log in on the Vendor tab with ' . $_POST['email'] . '.';
    }
    set_flash($msg);
    header('Location: ' . safe_redirect('admin.php?tab=vendors'));
    exit;

  case 'vendor_update':
    deny_unless($user, ['admin']);
    vendor_update((int)$_POST['id'], $_POST);
    set_flash(!empty($_POST['email']) && !empty($_POST['password'])
      ? 'Vendor updated. Login set for ' . $_POST['email'] . '.'
      : 'Vendor updated.');
    header('Location: ' . safe_redirect('admin.php?tab=vendors'));
    exit;

  case 'vendor_delete':
    deny_unless($user, ['admin']);
    vendor_delete((int)$_POST['id']);
    set_flash('Vendor removed.', 'error');
    header('Location: ' . safe_redirect('admin.php?tab=vendors'));
    exit;

  case 'shop_settings_save':
    if (!$user || ($user['role'] ?? '') !== 'admin') { header('Location: login.php'); exit; }
    shop_settings_save([
      'shopName' => trim($_POST['shopName'] ?? ''),
      'tagline'  => trim($_POST['tagline'] ?? ''),
      'address'  => trim($_POST['address'] ?? ''),
      'phone'    => trim($_POST['phone'] ?? ''),
      'email'    => trim($_POST['email'] ?? ''),
    ]);
    set_flash('Shop settings saved.');
    header('Location: ' . safe_redirect('admin.php?tab=setup'));
    exit;

  case 'pickup_center_save':
    if (!$user || ($user['role'] ?? '') !== 'admin') { header('Location: login.php'); exit; }
    shop_settings_save([
      'pickupCenterName'    => trim($_POST['pickupCenterName'] ?? ''),
      'pickupCenterAddress' => trim($_POST['pickupCenterAddress'] ?? ''),
      'pickupCenterFee'     => (string) max(0, (int) ($_POST['pickupCenterFee'] ?? 0)),
    ]);
    set_flash('Collection centre saved.');
    header('Location: ' . safe_redirect('admin.php?tab=setup'));
    exit;

  case 'admin_product_add':
    if (!$user || ($user['role'] ?? '') !== 'admin') { header('Location: login.php'); exit; }
    $data = $_POST; // vendor comes from the selected vendor in the form
    $img  = save_uploaded_image('image_file');
    if ($img) $data['image'] = $img;
    product_add($data);
    set_flash('Product "' . ($_POST['name'] ?: 'New Product') . '" added.');
    header('Location: ' . safe_redirect('admin.php?tab=setup'));
    exit;

  case 'offer_add':
    if (!$user || !in_array($user['role'] ?? '', ['admin', 'superadmin'], true)) { header('Location: login.php'); exit; }
    $start = trim($_POST['start_date'] ?? '');
    $end = trim($_POST['end_date'] ?? '');
    if ($start === '' || $end === '' || $end < $start) {
      set_flash('Please choose a valid offer date range.', 'error');
      header('Location: ' . safe_redirect($_POST['redirect'] ?? 'index.php'));
      exit;
    }
    if ((int) ($_POST['discount_value'] ?? 0) <= 0) {
      set_flash('Please enter a discount amount greater than zero.', 'error');
      header('Location: ' . safe_redirect($_POST['redirect'] ?? 'index.php'));
      exit;
    }
    offer_add($_POST + ['created_by' => $user['name'] ?? $user['email'] ?? '']);
    set_flash('Offer published — customers can now apply it at checkout.');
    header('Location: ' . safe_redirect($_POST['redirect'] ?? 'index.php'));
    exit;

  case 'toggle_hygiene':
    if (!$user || !in_array($user['role'] ?? '', ['admin', 'superadmin'], true)) { header('Location: login.php'); exit; }
    $type = $_POST['type'] ?? '';
    $hid  = (int) ($_POST['id'] ?? 0);
    if ($type === 'vendor')      { $on = vendor_toggle_hygiene($hid);  $label = 'Store'; }
    elseif ($type === 'product') { $on = product_toggle_hygiene($hid); $label = 'Product'; }
    else { set_flash('Unknown item.', 'error'); header('Location: ' . safe_redirect('admin.php')); exit; }
    set_flash($label . ($on ? ' marked Hygiene Certified.' : ' hygiene certification removed.'), $on ? 'success' : 'error');
    header('Location: ' . safe_redirect($_POST['redirect'] ?? 'admin.php'));
    exit;

  case 'account_revoke':
    if (!$user || ($user['role'] ?? '') !== 'admin') { header('Location: login.php'); exit; }
    $target = strtolower(trim($_POST['email'] ?? ''));
    if ($target !== '' && strtolower($user['email'] ?? '') === $target) {
      set_flash("You can't revoke your own login while signed in.", 'error');
    } else {
      account_delete($target);
      set_flash('Login access revoked for ' . $target . '.', 'error');
    }
    header('Location: ' . safe_redirect('admin.php?tab=users'));
    exit;

  /* ------------------------------- supplier ------------------------------- */
  case 'supplier_request':
    deny_unless($user, ['supplier']);
    if (!in_array($_POST['status'] ?? '', ['Approved', 'Rejected'], true)) deny_with('Unknown request status.', 'supplier.php');
    supplier_request_set_status((int)$_POST['id'], $_POST['status']);
    set_flash('Request ' . $_POST['status'] . '.', $_POST['status'] === 'Approved' ? 'success' : 'error');
    header('Location: ' . safe_redirect('supplier.php'));
    exit;

  case 'sup_product_add':
    deny_unless($user, ['supplier']);
    supplier_product_add(['supplier' => $user['email'] ?? ''] + $_POST);
    set_flash('Product "' . ($_POST['name'] ?: 'New Product') . '" added.');
    header('Location: ' . safe_redirect('supplier.php?tab=products'));
    exit;

  case 'sup_product_update':
    deny_unless($user, ['supplier']);
    if (!db_row("SELECT 1 FROM supplier_products WHERE id = :id AND supplier = :s", [':id' => (int) ($_POST['id'] ?? 0), ':s' => $user['email'] ?? ''])) deny_with('You can only edit your own products.', 'supplier.php?tab=products');
    supplier_product_update((int)$_POST['id'], $_POST);
    set_flash('Product updated.');
    header('Location: ' . safe_redirect('supplier.php?tab=products'));
    exit;

  case 'sup_product_delete':
    deny_unless($user, ['supplier']);
    if (!db_row("SELECT 1 FROM supplier_products WHERE id = :id AND supplier = :s", [':id' => (int) ($_POST['id'] ?? 0), ':s' => $user['email'] ?? ''])) deny_with('You can only delete your own products.', 'supplier.php?tab=products');
    supplier_product_delete((int)$_POST['id']);
    set_flash('Product deleted.', 'error');
    header('Location: ' . safe_redirect('supplier.php?tab=products'));
    exit;

  /* ------------------------------- delivery ------------------------------- */
  case 'delivery_advance':
    if (!$user || ($user['role'] ?? '') !== 'delivery') { header('Location: login.php'); exit; }
    $before = delivery_for_order($_POST['id'] ?? '');
    // Only the partner the job is assigned to can pick it up / complete it.
    $me = delivery_partner_by_email($user['email'] ?? '');
    if (!$before || !$me || (int) ($before['partnerId'] ?? 0) !== (int) $me['id']) {
      deny_with('That delivery is not assigned to you.', 'delivery.php?tab=active');
    }
    delivery_advance($_POST['id'] ?? '', $user['name'] ?? '');
    // A "Picked Up" row that we just completed means cash (for COD) was collected.
    if ($before && ($before['status'] ?? '') === 'Picked Up') {
      $pay = payment_for_order($_POST['id'] ?? '');
      set_flash(($pay && !empty($pay['collectedBy']))
        ? ('Delivered. ₹' . (int) $pay['amount'] . ' cash collected — the store has been notified.')
        : ('Delivery ' . ($_POST['id'] ?? '') . ' completed.'));
    } else {
      set_flash('Delivery ' . ($_POST['id'] ?? '') . ' updated.');
    }
    header('Location: ' . safe_redirect('delivery.php'));
    exit;

  case 'delivery_profile_save':
    deny_unless($user, ['delivery']);
    $me = delivery_partner_by_email($user['email'] ?? '');
    if (!$me) $me = delivery_profile_create(['name' => $user['name'] ?? '', 'email' => $user['email'] ?? '', 'phone' => $user['phone'] ?? '', 'vehicle' => 'Bike']);
    $back = 'delivery.php?tab=profile';

    $fields = $_POST;
    if (trim($fields['name'] ?? '') === '' || trim($fields['phone'] ?? '') === '' || trim($fields['address'] ?? '') === '') {
      deny_with('Please fill in your full name, contact number and address.', $back);
    }
    if (!preg_match('/^\+?[0-9][0-9\s-]{8,15}$/', trim($fields['phone']))) deny_with('Please enter a valid contact number.', $back);

    $photo = save_uploaded_image('photo_file');
    if (upload_attempted('photo_file') && !$photo) deny_with('Profile photo must be a JPG, PNG, WebP or GIF under 3 MB.', $back);
    if (!$photo && empty($me['photo'])) deny_with('Please upload a profile photograph.', $back);

    // ID proof: re-submitted whenever the type, number or document changes.
    $idType   = (string) ($fields['id_type'] ?? '');
    $idNumRaw = trim((string) ($fields['id_number'] ?? ''));
    $idChanged = upload_attempted('id_file') || $idType !== (string) ($me['idType'] ?? '')
              || ($idNumRaw !== '' && strtoupper(preg_replace('/[\s-]+/', '', $idNumRaw)) !== (string) ($me['idNumber'] ?? ''));
    $id = null;
    if ($idChanged) {
      if (!in_array($idType, PARTNER_ID_TYPES, true)) deny_with('Please choose Aadhaar Card, PAN Card or Voter ID.', $back);
      // A blank number keeps the saved one (when the document type is unchanged).
      $numSrc = $idNumRaw !== '' ? $idNumRaw : ($idType === (string) ($me['idType'] ?? '') ? (string) ($me['idNumber'] ?? '') : '');
      $num = partner_id_number_clean($idType, $numSrc);
      if ($num === null) deny_with('That ' . $idType . ' number doesn\'t look right — please check it.', $back);
      $doc = save_private_document('id_file');
      if (upload_attempted('id_file') && !$doc) deny_with('ID proof must be a JPG, PNG, WebP or PDF under 5 MB.', $back);
      if (!$doc && empty($me['idDoc'])) deny_with('Please upload a photo or scan of your ' . $idType . '.', $back);
      $id = ['type' => $idType, 'number' => $num, 'doc' => $doc ?? ''];
    }

    delivery_partner_save_profile((int) $me['id'], $fields, $photo, $id);
    db_exec("UPDATE accounts SET name = :n, phone = :p WHERE lower(email) = lower(:e)",
      [':n' => trim($fields['name']), ':p' => trim($fields['phone']), ':e' => $user['email'] ?? '']);
    $_SESSION['user']['name']  = trim($fields['name']);
    $_SESSION['user']['phone'] = trim($fields['phone']);
    set_flash($id ? 'Profile saved. Your ID proof has been sent for verification.' : 'Profile saved.');
    header('Location: ' . $back);
    exit;

  case 'partner_review':
    deny_unless($user, ['admin']);
    $pid = (int) ($_POST['id'] ?? 0);
    $approve = ($_POST['decision'] ?? '') === 'approve';
    $p = delivery_partner_find($pid);
    if (!$p || empty($p['idDoc'])) deny_with('This partner has not uploaded an ID proof yet.', 'admin.php?tab=delivery');
    delivery_partner_review($pid, $approve, (string) ($_POST['note'] ?? ''));
    set_flash($p['name'] . ($approve ? ' is verified and can now receive orders.' : '\'s ID was rejected — they have been asked to re-upload.'), $approve ? 'success' : 'error');
    header('Location: admin.php?tab=delivery');
    exit;

  /* --------------------------- centralized pickup -------------------------- */
  case 'pickup_ready':
    // A shop confirms its items are ready at the collection centre.
    if (!$user || ($user['role'] ?? '') !== 'vendor') { header('Location: login.php'); exit; }
    $oid  = $_POST['id'] ?? '';
    $shop = $user['shopName'] ?? '';
    $o = db_row("SELECT * FROM orders WHERE id = :id", [':id' => $oid]);
    if ($o && ($o['deliveryOption'] ?? '') === 'Centralized Pickup' && $shop !== '' && in_array($shop, pickup_shops_for_order($oid), true)) {
      pickup_mark_ready($oid, $shop);
      set_flash('Marked ready for the collection centre.');
    } else {
      set_flash('Could not update readiness for this order.', 'error');
    }
    header('Location: ' . safe_redirect('vendor.php?tab=orders'));
    exit;

  case 'pickup_collected':
    // The customer confirms they have collected their complete order.
    if (!$user || ($user['role'] ?? '') !== 'customer') { header('Location: login.php'); exit; }
    $oid = $_POST['id'] ?? '';
    $o = db_row("SELECT * FROM orders WHERE id = :id", [':id' => $oid]);
    if ($o && strtolower($o['customerEmail'] ?? '') === strtolower($user['email'] ?? '')
        && ($o['deliveryOption'] ?? '') === 'Centralized Pickup'
        && !in_array($o['status'] ?? '', ['Delivered', 'Cancelled'], true)
        && pickup_all_ready($oid)) {
      order_set_status($oid, 'Delivered');              // marks the order done + settles payment
      if (!order_is_prepaid($o)) payment_collect_cash($oid, pickup_center()['name']); // COD paid at the centre
      notify_order_vendors($o, "Order $oid collected", 'The customer collected their order from ' . pickup_center()['name'] . '.', 'vendor.php?tab=payments');
      set_flash('Thanks! Your order is marked as collected.');
    } else {
      set_flash('This order is not ready to collect yet.', 'error');
    }
    header('Location: ' . safe_redirect('orders.php'));
    exit;

  default:
    set_flash('Unknown action.', 'error');
    header('Location: ' . safe_redirect('index.php'));
    exit;
}
