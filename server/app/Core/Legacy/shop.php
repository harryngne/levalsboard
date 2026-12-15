<?php
/* =====================================================================================
 * 11.29 · Cửa hàng: bán thêm hàng ngoài gói VPN (tài khoản mạng xã hội, key phần mềm, dịch vụ…)
 *  - Danh mục (pt_shop_cats) → sản phẩm (pt_products)
 *  - Giao hàng: "stock" = tự giao từ kho (pt_stock, mỗi dòng 1 món, mua là nhận ngay) | "manual" = admin giao tay
 *  - Thanh toán bằng số dư ví (như mua gói); thiếu tiền → trả need_topup để trang khách chuyển sang nạp
 * ===================================================================================== */

const PT_SHOP_IMG_RE = '/^prod-[a-f0-9]{16}\.(webp|png|jpg)$/';
function ptShopImg(?string $v): string {
    $v = (string)$v;
    if (str_starts_with($v, 'upload:')) { $f = substr($v, 7); return preg_match(PT_SHOP_IMG_RE, $f) ? '/api/v1/portal/shop/img?f=' . rawurlencode($f) : ''; }
    if (str_starts_with($v, 'preset:')) { $f = substr($v, 7); return preg_match('/^[a-z0-9_-]{1,32}\.(svg|webp|png)$/D', $f) ? '/icons/shop/' . $f : ''; }
    if (str_starts_with($v, 'url:')) return substr($v, 4);
    if (preg_match('#^/icons/shop/[a-z0-9_-]{1,32}\.(svg|webp|png)$#D', $v)) return $v;
    return '';
}
function ptShopImgDrop(?string $v): void { $v = (string)$v; if (str_starts_with($v, 'upload:') && preg_match(PT_SHOP_IMG_RE, $f = substr($v, 7))) @unlink(ptBgDir() . '/' . $f); }
function ptStockLeft(int $pid): int { $s = db()->prepare('SELECT COUNT(*) FROM pt_stock WHERE product_id = ? AND order_id IS NULL'); $s->execute([$pid]); return (int)$s->fetchColumn(); }
function ptStockCounts(): array {
    $o = []; foreach (db()->query('SELECT product_id, COUNT(*) c FROM pt_stock WHERE order_id IS NULL GROUP BY product_id')->fetchAll() as $r) $o[(int)$r['product_id']] = (int)$r['c'];
    return $o;
}
function ptProductOut(array $p, array $stock, bool $admin = false): array {
    $o = ['id' => (int)$p['id'], 'cat_id' => $p['cat_id'] === null ? null : (int)$p['cat_id'], 'name' => $p['name'], 'summary' => (string)$p['summary'], 'body' => (string)$p['body'],
        'image' => ptShopImg($p['image']), 'price' => (int)$p['price'], 'price_old' => $p['price_old'] === null ? null : (int)$p['price_old'], 'delivery' => $p['delivery'],
        'min_qty' => max(1, (int)$p['min_qty']), 'max_qty' => max(1, (int)$p['max_qty']), 'sold' => (int)$p['sold'], 'badge' => (string)$p['badge'],
        'need_note' => (bool)$p['need_note'], 'note_label' => (string)$p['note_label'], 'stock' => $p['delivery'] === 'stock' ? ($stock[(int)$p['id']] ?? 0) : null];
    if ($admin) $o += ['image_raw' => (string)$p['image'], 'show' => (bool)$p['show_product'], 'sort' => (int)$p['sort']];
    return $o;
}
function ptShopOrderOut(array $o, bool $admin = false): array {
    $r = ['id' => (int)$o['id'], 'trade_no' => $o['trade_no'], 'product_id' => $o['product_id'] === null ? null : (int)$o['product_id'], 'product' => $o['product_name'], 'qty' => (int)$o['qty'],
        'price' => (int)$o['price'], 'total' => (int)$o['total'], 'status' => $o['status'], 'delivered' => $o['delivered'] !== null ? (json_decode((string)$o['delivered'], true) ?: []) : [],
        'note' => (string)$o['note'], 'admin_note' => (string)$o['admin_note'], 'cart_no' => $o['cart_no'] ?? null, 'created_at' => iso($o['created_at']), 'done_at' => iso($o['done_at'])];
    if ($admin) $r += ['account_id' => (int)$o['account_id'], 'email' => $o['email'] ?? null];
    return $r;
}

/** Mua hàng bằng số dư (1 giao dịch): trừ tiền có điều kiện, lấy N dòng kho chưa bán (UPDATE có điều kiện để 2 người không lấy trùng) */
function ptShopBuy(array $a, int $pid, int $qty, string $note): array {
    $p = db()->prepare('SELECT * FROM pt_products WHERE id = ? AND show_product = 1'); $p->execute([$pid]); $p = $p->fetch();
    if (!$p) fail('Sản phẩm không còn bán.', 404);
    if ($p['cat_id'] !== null) { $c = db()->prepare('SELECT show_cat FROM pt_shop_cats WHERE id = ?'); $c->execute([$p['cat_id']]); if ((string)$c->fetchColumn() === '0') fail('Sản phẩm không còn bán.', 404); }
    $min = max(1, (int)$p['min_qty']); $max = max($min, (int)$p['max_qty']);
    if ($qty < $min || $qty > $max) fail("Số lượng mỗi đơn từ $min đến $max.");
    if ($p['need_note'] && trim($note) === '') fail('Vui lòng nhập ' . ($p['note_label'] ?: 'thông tin cần cho đơn hàng') . '.');
    $total = (int)$p['price'] * $qty;
    $stock = $p['delivery'] === 'stock';
    if ($stock && ($left = ptStockLeft($pid)) < $qty) fail($left ? 'Kho chỉ còn ' . $left . ' — giảm số lượng.' : 'Sản phẩm tạm hết hàng — quay lại sau nhé.');
    $pdo = db(); $pdo->beginTransaction();
    try {
        $u = $pdo->prepare('UPDATE pt_accounts SET balance = balance - ?, cashable = CASE WHEN balance - ? < 0 THEN 0 WHEN balance - ? < cashable THEN balance - ? ELSE cashable END, updated_at = ? WHERE id = ? AND balance >= ?');
        $u->execute([$total, $total, $total, $total, lnow(), $a['id'], $total]);
        if ($u->rowCount() !== 1) {
            $pdo->rollBack(); $short = $total - (int)(ptAcc((int)$a['id'])['balance'] ?? 0);
            out(['error' => 'Số dư không đủ — cần nạp thêm ' . ptMoney(max(0, $short)) . '.', 'code' => 'need_topup', 'short' => max(0, $short)], 402);
        }
        do { $no = gmdate('ymdHis') . random_int(100000, 999999); $e = $pdo->prepare('SELECT COUNT(*) FROM pt_shop_orders WHERE trade_no = ?'); $e->execute([$no]); } while ((int)$e->fetchColumn());
        $pdo->prepare('INSERT INTO pt_shop_orders (trade_no, account_id, product_id, product_name, qty, price, total, status, note, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$no, $a['id'], $pid, $p['name'], $qty, (int)$p['price'], $total, 'pending', mb_substr(trim($note), 0, 500) ?: null, lnow()]);
        $oid = (int)$pdo->lastInsertId();
        $items = [];
        if ($stock) {
            $ids = $pdo->prepare("SELECT id FROM pt_stock WHERE product_id = ? AND order_id IS NULL ORDER BY id LIMIT $qty"); $ids->execute([$pid]); $ids = $ids->fetchAll(PDO::FETCH_COLUMN);
            $claim = $pdo->prepare('UPDATE pt_stock SET order_id = ?, sold_at = ? WHERE id = ? AND order_id IS NULL'); $got = 0;
            foreach ($ids as $sid) { $claim->execute([$oid, lnow(), $sid]); $got += $claim->rowCount(); }
            if ($got !== $qty) { $pdo->rollBack(); fail('Hàng vừa được người khác mua hết — thử lại.', 409); }
            $c = $pdo->prepare('SELECT content FROM pt_stock WHERE order_id = ? ORDER BY id'); $c->execute([$oid]); $items = $c->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare("UPDATE pt_shop_orders SET status = 'done', delivered = ?, done_at = ? WHERE id = ?")->execute([json_encode($items, JSON_UNESCAPED_UNICODE), lnow(), $oid]);
        }
        $pdo->prepare('UPDATE pt_products SET sold = sold + ? WHERE id = ?')->execute([$qty, $pid]);
        $b = (int)$pdo->query('SELECT balance FROM pt_accounts WHERE id = ' . (int)$a['id'])->fetchColumn();
        $pdo->prepare('INSERT INTO pt_ledger (account_id, delta, balance, kind, note, created_at) VALUES (?,?,?,?,?,?)')->execute([$a['id'], -$total, $b, 'buy', mb_substr('Mua ' . $p['name'] . ($qty > 1 ? " ×$qty" : '') . " (#$no)", 0, 200), lnow()]);
        $pdo->commit();
    } catch (\App\Core\ApiResponse $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (ptCfg('pt_shop_comm') === '1') ptCommission($a, $oid, $total, 'shop');
    if ($stock) ptNotify($a, 'order', 'Đã giao: ' . $p['name'], 'Đơn #' . $no . ' đã giao ' . $qty . ' món. Mở Cửa hàng → Đơn của tôi để xem.', false, true);
    else { ptNotify($a, 'order', 'Đã nhận đơn: ' . $p['name'], 'Đơn #' . $no . ' đang chờ xử lý — bạn sẽ nhận thông báo khi giao xong.', false, false);
        ptAdminTg("🛒 Đơn cần giao tay #$no: {$a['email']} — {$p['name']} ×$qty (" . ptMoney($total) . ')' . (trim($note) !== '' ? "\n“" . mb_substr(trim($note), 0, 200) . '”' : ''), true); }
    $s = db()->prepare('SELECT * FROM pt_shop_orders WHERE id = ?'); $s->execute([$oid]);
    return ptShopOrderOut($s->fetch());
}

/* ---------- Giỏ hàng máy chủ (theo tài khoản, như Shopee) ---------- */
function ptCartRows(int $aid): array {
    $s = db()->prepare('SELECT product_id, qty, note FROM pt_cart WHERE account_id = ? ORDER BY id'); $s->execute([$aid]);
    return array_map(fn($r) => ['product_id' => (int)$r['product_id'], 'qty' => (int)$r['qty'], 'note' => (string)($r['note'] ?? '')], $s->fetchAll());
}
/** Giới hạn số lượng theo min/max/kho; null nếu sản phẩm không còn bán. */
function ptCartClampProduct(int $pid, int $qty): ?array {
    $p = db()->prepare('SELECT * FROM pt_products WHERE id = ? AND show_product = 1'); $p->execute([$pid]); $p = $p->fetch();
    if (!$p) return null;
    if ($p['cat_id'] !== null) { $c = db()->prepare('SELECT show_cat FROM pt_shop_cats WHERE id = ?'); $c->execute([$p['cat_id']]); if ((string)$c->fetchColumn() === '0') return null; }
    $min = max(1, (int)$p['min_qty']); $cap = max($min, (int)$p['max_qty']);
    if ($p['delivery'] === 'stock') $cap = min($cap, max(0, ptStockLeft($pid)));
    return ['p' => $p, 'min' => $min, 'cap' => $cap, 'qty' => max($min, min(max($cap, 0), $qty))];
}

/** Số tiền giảm của mã cho cửa hàng (dùng lại pt_coupons, cờ for_shop; bỏ điều kiện gói/chu kỳ của VPN). */
function ptShopCouponDiscount(array $c, array $a, int $total): int {
    if (!(int)($c['for_shop'] ?? 0)) fail('Mã giảm giá không dùng cho cửa hàng.');
    if (!(int)$c['show_coupon']) fail('Mã giảm giá đã ngừng.');
    if ($c['starts_at'] && strtotime($c['starts_at'] . ' UTC') > time()) fail('Mã giảm giá chưa tới ngày dùng.');
    if ($c['ends_at'] && strtotime($c['ends_at'] . ' UTC') < time()) fail('Mã giảm giá đã hết hạn.');
    if ((int)$c['max_uses'] > 0 && (int)$c['uses'] >= (int)$c['max_uses']) fail('Mã giảm giá đã hết lượt.');
    if ((int)$c['per_user'] > 0) { $s = db()->prepare('SELECT COUNT(*) FROM pt_coupon_uses WHERE coupon_id = ? AND account_id = ?'); $s->execute([$c['id'], $a['id']]); if ((int)$s->fetchColumn() >= (int)$c['per_user']) fail('Bạn đã dùng hết lượt của mã này.'); }
    $d = (int)$c['percent'] > 0 ? (int)floor($total * min(100, (int)$c['percent']) / 100) : (int)$c['amount'];
    return max(0, min($total, $d));
}

/** Giỏ hàng: mua TẤT CẢ sản phẩm trong giỏ máy chủ trong MỘT lần thanh toán — 1 lần trừ ví cho tổng, mỗi sản phẩm là 1 đơn con (chung cart_no), atomic. */
function ptShopCheckout(array $a, string $coupon = ''): array {
    $lines = [];
    foreach (ptCartRows((int)$a['id']) as $it) {
        $lines[] = ['pid' => (int)$it['product_id'], 'qty' => max(1, (int)$it['qty']), 'note' => (string)$it['note']];
        if (count($lines) >= 50) break;
    }
    if (!$lines) fail('Giỏ hàng trống.');
    $cartNo = gmdate('ymdHis') . random_int(100000, 999999);
    // Kiểm tra & tính tổng TRƯỚC khi vào giao dịch
    $plan = []; $total = 0;
    foreach ($lines as $ln) {
        $p = db()->prepare('SELECT * FROM pt_products WHERE id = ? AND show_product = 1'); $p->execute([$ln['pid']]); $p = $p->fetch();
        if (!$p) fail('Một sản phẩm trong giỏ không còn bán — hãy xoá khỏi giỏ.', 404);
        if ($p['cat_id'] !== null) { $c = db()->prepare('SELECT show_cat FROM pt_shop_cats WHERE id = ?'); $c->execute([$p['cat_id']]); if ((string)$c->fetchColumn() === '0') fail('Sản phẩm “' . $p['name'] . '” không còn bán.', 404); }
        $min = max(1, (int)$p['min_qty']); $max = max($min, (int)$p['max_qty']);
        if ($ln['qty'] < $min || $ln['qty'] > $max) fail('“' . $p['name'] . '”: số lượng mỗi đơn từ ' . $min . ' đến ' . $max . '.');
        if ($p['need_note'] && trim($ln['note']) === '') fail('“' . $p['name'] . '”: vui lòng nhập ' . ($p['note_label'] ?: 'thông tin cần cho đơn hàng') . '.');
        $stock = $p['delivery'] === 'stock';
        if ($stock && ptStockLeft($ln['pid']) < $ln['qty']) fail('“' . $p['name'] . '” không đủ hàng — giảm số lượng hoặc xoá khỏi giỏ.');
        $sub = (int)$p['price'] * $ln['qty']; $total += $sub;
        $plan[] = ['p' => $p, 'qty' => $ln['qty'], 'note' => trim($ln['note']), 'stock' => $stock, 'sub' => $sub];
    }
    // Mã giảm giá cho cửa hàng (tuỳ chọn)
    $discount = 0; $cpId = 0;
    if ($coupon !== '') { $cc = ptCouponFind($coupon); if (!$cc) fail('Mã giảm giá không đúng.'); $discount = ptShopCouponDiscount($cc, $a, $total); $cpId = (int)$cc['id']; }
    $pay = max(0, $total - $discount);
    $pdo = db(); $pdo->beginTransaction();
    $orders = []; $manual = [];
    try {
        $u = $pdo->prepare('UPDATE pt_accounts SET balance = balance - ?, cashable = CASE WHEN balance - ? < 0 THEN 0 WHEN balance - ? < cashable THEN balance - ? ELSE cashable END, updated_at = ? WHERE id = ? AND balance >= ?');
        $u->execute([$pay, $pay, $pay, $pay, lnow(), $a['id'], $pay]);
        if ($u->rowCount() !== 1) {
            $pdo->rollBack(); $short = $pay - (int)(ptAcc((int)$a['id'])['balance'] ?? 0);
            out(['error' => 'Số dư không đủ — cần nạp thêm ' . ptMoney(max(0, $short)) . '.', 'code' => 'need_topup', 'short' => max(0, $short)], 402);
        }
        $remPay = $pay; $idx = 0; $nPlan = count($plan);
        foreach ($plan as $it) {
            $idx++;
            $p = $it['p']; $qty = $it['qty']; $pid = (int)$p['id'];
            $netSub = $total > 0 ? ($idx === $nPlan ? max(0, $remPay) : (int)floor($it['sub'] * $pay / $total)) : 0;
            $remPay -= $netSub;
            do { $no = gmdate('ymdHis') . random_int(100000, 999999); $e = $pdo->prepare('SELECT COUNT(*) FROM pt_shop_orders WHERE trade_no = ?'); $e->execute([$no]); } while ((int)$e->fetchColumn());
            $pdo->prepare('INSERT INTO pt_shop_orders (trade_no, cart_no, account_id, product_id, product_name, qty, price, total, status, note, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$no, $cartNo, $a['id'], $pid, $p['name'], $qty, (int)$p['price'], $netSub, 'pending', mb_substr($it['note'], 0, 500) ?: null, lnow()]);
            $oid = (int)$pdo->lastInsertId();
            if ($it['stock']) {
                $ids = $pdo->prepare("SELECT id FROM pt_stock WHERE product_id = ? AND order_id IS NULL ORDER BY id LIMIT $qty"); $ids->execute([$pid]); $ids = $ids->fetchAll(PDO::FETCH_COLUMN);
                $claim = $pdo->prepare('UPDATE pt_stock SET order_id = ?, sold_at = ? WHERE id = ? AND order_id IS NULL'); $got = 0;
                foreach ($ids as $sid) { $claim->execute([$oid, lnow(), $sid]); $got += $claim->rowCount(); }
                if ($got !== $qty) { $pdo->rollBack(); fail('“' . $p['name'] . '” vừa hết hàng — thử lại.', 409); }
                $cont = $pdo->prepare('SELECT content FROM pt_stock WHERE order_id = ? ORDER BY id'); $cont->execute([$oid]); $cont = $cont->fetchAll(PDO::FETCH_COLUMN);
                $pdo->prepare("UPDATE pt_shop_orders SET status = 'done', delivered = ?, done_at = ? WHERE id = ?")->execute([json_encode($cont, JSON_UNESCAPED_UNICODE), lnow(), $oid]);
            } else { $manual[] = $p['name'] . ' ×' . $qty; }
            $pdo->prepare('UPDATE pt_products SET sold = sold + ? WHERE id = ?')->execute([$qty, $pid]);
            $orders[] = ['oid' => $oid, 'sub' => $netSub, 'no' => $no];
        }
        if ($cpId && $discount > 0) {
            $cu = $pdo->prepare('UPDATE pt_coupons SET uses = uses + 1 WHERE id = ? AND (max_uses = 0 OR uses < max_uses)'); $cu->execute([$cpId]);
            if ($cu->rowCount() !== 1) { $pdo->rollBack(); fail('Mã giảm giá vừa hết lượt — thử lại.', 409); }
            $pdo->prepare('INSERT INTO pt_coupon_uses (coupon_id, account_id, order_id, amount, created_at) VALUES (?,?,?,?,?)')->execute([$cpId, $a['id'], $orders[0]['oid'] ?? 0, $discount, lnow()]);
        }
        $b = (int)$pdo->query('SELECT balance FROM pt_accounts WHERE id = ' . (int)$a['id'])->fetchColumn();
        $pdo->prepare('INSERT INTO pt_ledger (account_id, delta, balance, kind, note, created_at) VALUES (?,?,?,?,?,?)')->execute([$a['id'], -$pay, $b, 'buy', mb_substr('Mua ' . count($plan) . ' sản phẩm (giỏ hàng)' . ($discount > 0 ? ' − giảm ' . $discount : ''), 0, 200), lnow()]);
        $pdo->commit();
    } catch (\App\Core\ApiResponse $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    db()->prepare('DELETE FROM pt_cart WHERE account_id = ?')->execute([$a['id']]);   // mua xong → dọn giỏ
    if (ptCfg('pt_shop_comm') === '1') foreach ($orders as $o) if ($o['sub'] > 0) ptCommission($a, $o['oid'], $o['sub'], 'shop');
    ptNotify($a, 'order', 'Đã đặt ' . count($plan) . ' sản phẩm', 'Thanh toán ' . ptMoney($pay) . ($discount > 0 ? ' (đã giảm ' . ptMoney($discount) . ')' : '') . '. ' . ($manual ? count($manual) . ' món chờ giao tay — bạn sẽ nhận thông báo khi giao xong.' : 'Hàng trong kho đã giao xong — mở Cửa hàng → Đơn của tôi để xem.'), false, !$manual);
    if ($manual) ptAdminTg("🛒 Đơn giỏ hàng cần giao tay: {$a['email']} — " . implode(', ', array_slice($manual, 0, 20)) . ' (' . ptMoney($pay) . ')', true);
    $outOrders = [];
    foreach ($orders as $o) { $s = db()->prepare('SELECT * FROM pt_shop_orders WHERE id = ?'); $s->execute([$o['oid']]); $outOrders[] = ptShopOrderOut($s->fetch()); }
    return $outOrders;
}

/* ---------- Khách ---------- */
function ptShopRoute(string $action): void {
    switch ($action) {
    case 'pt_shop_img':   // ảnh sản phẩm / banner (công khai; tên file ngẫu nhiên → cache lâu)
        $f = (string)($_GET['f'] ?? ''); $path = ptBgDir() . '/' . $f;
        if (!preg_match(PT_SHOP_IMG_RE, $f) || !is_file($path)) fail('Không có ảnh.', 404);
        throw new \App\Core\ApiResponse(response()->file($path, ['Content-Type' => PT_IMG_MIME[pathinfo($f, PATHINFO_EXTENSION)], 'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]));

    case 'pt_shop':
        ptRequire(); session_write_close_compat();
        if (ptCfg('pt_shop_on') !== '1') out(['on' => false, 'cats' => [], 'products' => []]);
        $cats = db()->query('SELECT * FROM pt_shop_cats WHERE show_cat = 1 ORDER BY sort, id')->fetchAll(); $ok = array_flip(array_map(fn($c) => (int)$c['id'], $cats));
        $stock = ptStockCounts();
        $prods = array_values(array_filter(db()->query('SELECT * FROM pt_products WHERE show_product = 1 ORDER BY sort, id')->fetchAll(), fn($p) => $p['cat_id'] === null || isset($ok[(int)$p['cat_id']])));
        out(['on' => true, 'banner' => ['title' => ptCfg('pt_shop_title'), 'sub' => ptCfg('pt_shop_sub'), 'image' => ptAssetUrl('banner')], 'vpn' => ptCfg('pt_shop_vpn') === '1',
            'cats' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'icon' => (string)$c['icon']], $cats),
            'products' => array_map(fn($p) => ptProductOut($p, $stock), $prods)]);

    case 'pt_shop_buy':
        $a = ptRequire(); requirePost(); ptRate('shopbuy:' . $a['id'], 10);
        if (ptCfg('pt_shop_on') !== '1') fail('Cửa hàng đang tắt.', 404);
        $in = input();
        out(['ok' => true, 'order' => ptShopBuy($a, (int)($in['product_id'] ?? 0), (int)($in['qty'] ?? 1), (string)($in['note'] ?? '')), 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_shop_cart':   // giỏ hàng máy chủ (theo tài khoản — logout/đổi thiết bị vẫn còn)
        $a = ptRequire(); session_write_close_compat();
        out(['items' => ptCartRows((int)$a['id'])]);

    case 'pt_shop_cart_add':
        $a = ptRequire(); requirePost(); if (ptCfg('pt_shop_on') !== '1') fail('Cửa hàng đang tắt.', 404);
        $in = input(); $pid = (int)($in['product_id'] ?? 0); $add = max(1, (int)($in['qty'] ?? 1)); $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
        $cl = ptCartClampProduct($pid, $add); if (!$cl) fail('Sản phẩm không còn bán.', 404);
        if ($cl['cap'] < $cl['min']) fail('“' . $cl['p']['name'] . '” tạm hết hàng.');
        $ex = db()->prepare('SELECT qty, note FROM pt_cart WHERE account_id = ? AND product_id = ?'); $ex->execute([$a['id'], $pid]); $row = $ex->fetch();
        $qty = max($cl['min'], min($cl['cap'], ($row ? (int)$row['qty'] : 0) + $add));
        if ($row) db()->prepare('UPDATE pt_cart SET qty = ?, note = ?, updated_at = ? WHERE account_id = ? AND product_id = ?')->execute([$qty, $note ?: ($row['note'] ?? null), lnow(), $a['id'], $pid]);
        else db()->prepare('INSERT INTO pt_cart (account_id, product_id, qty, note, created_at, updated_at) VALUES (?,?,?,?,?,?)')->execute([$a['id'], $pid, $qty, $note ?: null, lnow(), lnow()]);
        out(['ok' => true, 'items' => ptCartRows((int)$a['id'])]);

    case 'pt_shop_cart_update':   // đặt số lượng (<=0 = xoá) + ghi chú
        $a = ptRequire(); requirePost();
        $in = input(); $pid = (int)($in['product_id'] ?? 0); $qty = (int)($in['qty'] ?? 0); $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
        if ($pid <= 0) fail('Thiếu sản phẩm.');
        if ($qty <= 0) { db()->prepare('DELETE FROM pt_cart WHERE account_id = ? AND product_id = ?')->execute([$a['id'], $pid]); out(['ok' => true, 'items' => ptCartRows((int)$a['id'])]); }
        $cl = ptCartClampProduct($pid, $qty); if (!$cl) { db()->prepare('DELETE FROM pt_cart WHERE account_id = ? AND product_id = ?')->execute([$a['id'], $pid]); fail('Sản phẩm không còn bán.', 404); }
        $ex = db()->prepare('SELECT 1 FROM pt_cart WHERE account_id = ? AND product_id = ?'); $ex->execute([$a['id'], $pid]);
        if ($ex->fetchColumn()) db()->prepare('UPDATE pt_cart SET qty = ?, note = ?, updated_at = ? WHERE account_id = ? AND product_id = ?')->execute([$cl['qty'], $note ?: null, lnow(), $a['id'], $pid]);
        else db()->prepare('INSERT INTO pt_cart (account_id, product_id, qty, note, created_at, updated_at) VALUES (?,?,?,?,?,?)')->execute([$a['id'], $pid, $cl['qty'], $note ?: null, lnow(), lnow()]);
        out(['ok' => true, 'items' => ptCartRows((int)$a['id'])]);

    case 'pt_shop_cart_clear':
        $a = ptRequire(); requirePost();
        db()->prepare('DELETE FROM pt_cart WHERE account_id = ?')->execute([$a['id']]);
        out(['ok' => true, 'items' => []]);

    case 'pt_shop_coupon':   // xem trước mã giảm giá cho giỏ hiện tại
        $a = ptRequire(); requirePost();
        $code = mb_substr(trim((string)(input()['coupon'] ?? '')), 0, 40);
        $total = 0; foreach (ptCartRows((int)$a['id']) as $it) { $cl = ptCartClampProduct((int)$it['product_id'], (int)$it['qty']); if ($cl) $total += (int)$cl['p']['price'] * $cl['qty']; }
        if ($total <= 0) fail('Giỏ hàng trống.');
        $c = ptCouponFind($code); if (!$c) fail('Mã giảm giá không đúng.');
        $d = ptShopCouponDiscount($c, $a, $total);
        out(['ok' => true, 'code' => $c['code'], 'percent' => (int)$c['percent'], 'discount' => $d, 'total' => $total, 'pay' => max(0, $total - $d)]);

    case 'pt_shop_checkout':   // giỏ hàng: mua tất cả trong giỏ máy chủ, 1 lần thanh toán
        $a = ptRequire(); requirePost(); ptRate('shopbuy:' . $a['id'], 20);
        if (ptCfg('pt_shop_on') !== '1') fail('Cửa hàng đang tắt.', 404);
        out(['ok' => true, 'orders' => ptShopCheckout($a, mb_substr(trim((string)(input()['coupon'] ?? '')), 0, 40)), 'account' => ptAccOut(ptAcc((int)$a['id']))]);

    case 'pt_shop_orders':
        $a = ptRequire(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM pt_shop_orders WHERE account_id = ? ORDER BY id DESC LIMIT 100'); $s->execute([$a['id']]);
        out(['orders' => array_map('ptShopOrderOut', $s->fetchAll())]);
    }
}

/* ---------- Quản trị ---------- */
function ptShopAdminRoute(string $action): void {
    switch ($action) {
    case 'admin_pt_shop':
        session_write_close_compat();
        $st = (string)($_GET['status'] ?? ''); $q = trim((string)($_GET['q'] ?? '')); $w = []; $args = [];
        if (in_array($st, ['pending', 'done', 'cancelled'], true)) { $w[] = 'o.status = ?'; $args[] = $st; }
        if ($q !== '') { $w[] = '(o.trade_no LIKE ? OR a.email LIKE ? OR o.product_name LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
        $s = db()->prepare('SELECT o.*, a.email FROM pt_shop_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id ' . ($w ? 'WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY o.status = \'pending\' DESC, o.id DESC LIMIT 200'); $s->execute($args);
        $stock = ptStockCounts(); $sold = [];
        foreach (db()->query('SELECT product_id, COUNT(*) c FROM pt_stock WHERE order_id IS NOT NULL GROUP BY product_id')->fetchAll() as $r) $sold[(int)$r['product_id']] = (int)$r['c'];
        out(['cats' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'icon' => (string)$c['icon'], 'sort' => (int)$c['sort'], 'show' => (bool)$c['show_cat']], db()->query('SELECT * FROM pt_shop_cats ORDER BY sort, id')->fetchAll()),
            'products' => array_map(fn($p) => ptProductOut($p, $stock, true) + ['stock_sold' => $sold[(int)$p['id']] ?? 0], db()->query('SELECT * FROM pt_products ORDER BY sort, id')->fetchAll()),
            'orders' => array_map(fn($o) => ptShopOrderOut($o, true), $s->fetchAll()),
            'pending' => (int)db()->query("SELECT COUNT(*) FROM pt_shop_orders WHERE status = 'pending'")->fetchColumn(),
            'stats' => db()->query("SELECT COUNT(*) n, COALESCE(SUM(total),0) s FROM pt_shop_orders WHERE status <> 'cancelled' AND created_at >= '" . gmdate('Y-m-d H:i:s', time() - 30 * 86400) . "'")->fetch(PDO::FETCH_ASSOC)]);

    case 'admin_pt_shop_save':
        requirePost(); $in = input(); $kind = (string)($in['kind'] ?? ''); $id = (int)($in['id'] ?? 0); $now = lnow();
        if ($kind === 'cat') {
            $name = trim(lstr('name', 60)); if ($name === '') fail('Nhập tên danh mục.');
            $v = [$name, mb_substr(trim((string)($in['icon'] ?? '')), 0, 16) ?: null, (int)($in['sort'] ?? 0), !empty($in['show']) ? 1 : 0];
            if ($id) db()->prepare('UPDATE pt_shop_cats SET name=?, icon=?, sort=?, show_cat=?, updated_at=? WHERE id=?')->execute([...$v, $now, $id]);
            else { db()->prepare('INSERT INTO pt_shop_cats (name, icon, sort, show_cat, created_at, updated_at) VALUES (?,?,?,?,?,?)')->execute([...$v, $now, $now]); $id = (int)db()->lastInsertId(); }
            adminLog('portal', "lưu danh mục cửa hàng #$id $name"); out(['ok' => true, 'id' => $id]);
        }
        if ($kind !== 'product') fail('Loại dữ liệu không hợp lệ.');
        $name = trim(lstr('name', 120)); if ($name === '') fail('Nhập tên sản phẩm.');
        $price = max(0, (int)($in['price'] ?? 0)); $old = isset($in['price_old']) && $in['price_old'] !== '' && $in['price_old'] !== null ? max(0, (int)$in['price_old']) : null;
        $cat = (int)($in['cat_id'] ?? 0) ?: null; if ($cat) { $c = db()->prepare('SELECT COUNT(*) FROM pt_shop_cats WHERE id = ?'); $c->execute([$cat]); if (!(int)$c->fetchColumn()) fail('Danh mục không tồn tại.'); }
        $img = trim((string)($in['image'] ?? ''));
        if ($img !== '' && !str_starts_with($img, 'upload:') && !str_starts_with($img, 'preset:')) {
            if (preg_match('#^(?:/icons)?/shop/([a-z0-9_-]{1,32}\.(?:svg|webp|png))$#D', $img, $m)) {
                $img = 'preset:' . $m[1];
            } elseif (preg_match('#^https://[^\s"\'<>]{4,290}$#D', $img)) {
                $img = 'url:' . $img;
            } else {
                fail('Link ảnh phải bắt đầu bằng https:// hoặc chọn logo có sẵn.');
            }
        }
        if (str_starts_with($img, 'preset:') && !preg_match('/^[a-z0-9_-]{1,32}\.(svg|webp|png)$/D', substr($img, 7))) fail('Ảnh mẫu không hợp lệ.');
        if (str_starts_with($img, 'upload:') && !preg_match(PT_SHOP_IMG_RE, substr($img, 7))) fail('Ảnh không hợp lệ.');
        $min = max(1, (int)($in['min_qty'] ?? 1)); $max = max($min, min(1000, (int)($in['max_qty'] ?? 10)));
        $v = [$cat, $name, mb_substr(trim((string)($in['summary'] ?? '')), 0, 200) ?: null, mb_substr((string)($in['body'] ?? ''), 0, 60000) ?: null, $img ?: null, $price, $old,
            ($in['delivery'] ?? '') === 'manual' ? 'manual' : 'stock', $min, $max, mb_substr(trim((string)($in['badge'] ?? '')), 0, 20) ?: null, !empty($in['need_note']) ? 1 : 0,
            mb_substr(trim((string)($in['note_label'] ?? '')), 0, 80) ?: null, !empty($in['show']) ? 1 : 0, (int)($in['sort'] ?? 0)];
        if ($id) {
            $prev = db()->prepare('SELECT image FROM pt_products WHERE id = ?'); $prev->execute([$id]); $prev = $prev->fetchColumn();
            db()->prepare('UPDATE pt_products SET cat_id=?, name=?, summary=?, body=?, image=?, price=?, price_old=?, delivery=?, min_qty=?, max_qty=?, badge=?, need_note=?, note_label=?, show_product=?, sort=?, updated_at=? WHERE id=?')->execute([...$v, $now, $id]);
            if ($prev && $prev !== ($img ?: null)) ptShopImgDrop($prev);
        } else { db()->prepare('INSERT INTO pt_products (cat_id, name, summary, body, image, price, price_old, delivery, min_qty, max_qty, badge, need_note, note_label, show_product, sort, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([...$v, $now, $now]); $id = (int)db()->lastInsertId(); }
        adminLog('portal', "lưu sản phẩm #$id $name"); out(['ok' => true, 'id' => $id]);

    case 'admin_pt_shop_del':
        requirePost(); $kind = (string)(input()['kind'] ?? ''); $id = int_in('id');
        if ($kind === 'cat') { db()->prepare('UPDATE pt_products SET cat_id = NULL WHERE cat_id = ?')->execute([$id]); db()->prepare('DELETE FROM pt_shop_cats WHERE id = ?')->execute([$id]); }
        elseif ($kind === 'product') {
            $p = db()->prepare('SELECT image FROM pt_products WHERE id = ?'); $p->execute([$id]); ptShopImgDrop($p->fetchColumn() ?: null);
            db()->prepare('DELETE FROM pt_stock WHERE product_id = ? AND order_id IS NULL')->execute([$id]); db()->prepare('DELETE FROM pt_products WHERE id = ?')->execute([$id]);
        } else fail('Loại dữ liệu không hợp lệ.');
        adminLog('portal', "xoá $kind cửa hàng #$id"); out(['ok' => true]);

    case 'admin_pt_shop_img':   // tải ảnh sản phẩm → trả "upload:prod-….webp" để gắn vào sản phẩm
        requirePost(); $up = uploaded('file', 5 * 1048576); if (!$up) fail('Chọn một ảnh.');
        out(['ok' => true, 'image' => 'upload:' . ptAssetSave('prod', $up)]);

    case 'admin_pt_shop_stock_edit':
    case 'admin_pt_shop_stock':   // xem / thêm / xoá kho của 1 sản phẩm
        $pid = (int)($_GET['id'] ?? input()['id'] ?? 0);
        $p = db()->prepare('SELECT * FROM pt_products WHERE id = ?'); $p->execute([$pid]); if (!$p->fetch()) fail('Không có sản phẩm này.', 404);
        if (request()->isMethod('GET')) {
            session_write_close_compat();
            $s = db()->prepare('SELECT id, content, created_at FROM pt_stock WHERE product_id = ? AND order_id IS NULL ORDER BY id LIMIT 500'); $s->execute([$pid]);
            out(['left' => ptStockLeft($pid), 'items' => array_map(fn($r) => ['id' => (int)$r['id'], 'content' => $r['content'], 'created_at' => iso($r['created_at'])], $s->fetchAll())]);
        }
        requirePost(); $in = input(); $op = (string)($in['op'] ?? 'add');
        if ($op === 'add') {
            $sep = ($in['sep'] ?? 'line') === 'blank' ? "/\R\s*\R/" : "/\R/";   // mỗi dòng 1 món, hoặc các món cách nhau bằng dòng trống (món nhiều dòng)
            $rows = array_values(array_filter(array_map('trim', preg_split($sep, (string)($in['lines'] ?? ''))), 'strlen'));
            if (!$rows) fail('Dán nội dung kho: mỗi dòng một món.'); if (count($rows) > 5000) fail('Tối đa 5000 món mỗi lần.');
            if (!empty($in['dedupe'])) {
                $have = db()->prepare('SELECT content FROM pt_stock WHERE product_id = ?'); $have->execute([$pid]); $have = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
                $rows = array_values(array_filter(array_unique($rows), fn($r) => !isset($have[$r])));
            }
            $ins = db()->prepare('INSERT INTO pt_stock (product_id, content, created_at) VALUES (?,?,?)'); $now = lnow();
            db()->beginTransaction(); foreach ($rows as $r) $ins->execute([$pid, mb_substr($r, 0, 4000), $now]); db()->commit();
            adminLog('portal', 'thêm ' . count($rows) . " món vào kho sản phẩm #$pid"); out(['ok' => true, 'added' => count($rows), 'left' => ptStockLeft($pid)]);
        }
        if ($op === 'delete') { db()->prepare('DELETE FROM pt_stock WHERE id = ? AND product_id = ? AND order_id IS NULL')->execute([(int)($in['item'] ?? 0), $pid]); out(['ok' => true, 'left' => ptStockLeft($pid)]); }
        if ($op === 'clear') { $n = db()->prepare('DELETE FROM pt_stock WHERE product_id = ? AND order_id IS NULL'); $n->execute([$pid]); adminLog('portal', "xoá kho chưa bán của sản phẩm #$pid"); out(['ok' => true, 'removed' => $n->rowCount(), 'left' => 0]); }
        fail('Thao tác không hợp lệ.');

    case 'admin_pt_shop_order':   // giao tay (nội dung giao) hoặc huỷ + hoàn tiền vào ví
        requirePost(); $in = input(); $s = db()->prepare('SELECT * FROM pt_shop_orders WHERE id = ?'); $s->execute([int_in('id')]); $o = $s->fetch();
        if (!$o) fail('Không có đơn này.', 404); $a = ptAcc((int)$o['account_id']);
        $op = (string)($in['op'] ?? ''); $note = mb_substr(trim((string)($in['admin_note'] ?? '')), 0, 500) ?: null;
        if ($op === 'deliver') {
            $items = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($in['content'] ?? ''))), 'strlen'));
            if (!$items) fail('Nhập nội dung giao cho khách.');
            $u = db()->prepare("UPDATE pt_shop_orders SET status = 'done', delivered = ?, admin_note = ?, done_at = ? WHERE id = ? AND status <> 'cancelled'"); $u->execute([json_encode($items, JSON_UNESCAPED_UNICODE), $note, lnow(), $o['id']]);
            if (!$u->rowCount()) fail('Đơn đã huỷ.');
            if ($a) ptNotify($a, 'order', 'Đã giao: ' . $o['product_name'], 'Đơn #' . $o['trade_no'] . ' đã được giao. Mở Cửa hàng → Đơn của tôi để xem.', true, true);
            adminLog('portal', "giao đơn cửa hàng #{$o['trade_no']}"); out(['ok' => true]);
        }
        if ($op === 'cancel') {
            $u = db()->prepare("UPDATE pt_shop_orders SET status = 'cancelled', admin_note = ?, done_at = ? WHERE id = ? AND status = 'pending'"); $u->execute([$note, lnow(), $o['id']]);
            if (!$u->rowCount()) fail('Chỉ huỷ được đơn đang chờ giao.');
            ptLedger((int)$o['account_id'], (int)$o['total'], 'refund', 'Hoàn tiền đơn #' . $o['trade_no'] . ($note ? ' — ' . $note : ''));
            ptCommCancelOrder((int)$o['id'], (int)$o['account_id']);
            if ($a) ptNotify($a, 'order', 'Đơn bị huỷ, đã hoàn tiền', 'Đơn #' . $o['trade_no'] . ' (' . $o['product_name'] . ') bị huỷ, ' . ptMoney((int)$o['total']) . ' đã về ví.' . ($note ? ' Lý do: ' . $note : ''), true, true);
            adminLog('portal', "huỷ đơn cửa hàng #{$o['trade_no']}"); out(['ok' => true]);
        }
        fail('Thao tác không hợp lệ.');
    }
}
/** Huỷ hoa hồng đang chờ của một đơn cửa hàng bị huỷ */
function ptCommCancelOrder(int $orderId, int $fromId): void {
    try { db()->prepare("UPDATE pt_comm_log SET status = 'cancelled' WHERE order_id = ? AND from_id = ? AND order_kind = 'shop' AND status = 'pending'")->execute([$orderId, $fromId]); } catch (Throwable $e) {}
}

/* =====================================================================================
 * 11.30 · Quản lý đơn hàng kiểu Xboard: gộp lệnh nạp (cần thanh toán), đơn gói VPN, đơn cửa hàng
 *  trạng thái chung như Xboard: pending (chờ thanh toán) · processing (đang xử lý) · done (hoàn tất) · cancelled (đã huỷ / hết hạn / lỗi)
 * ===================================================================================== */
const PT_ORD_STATUS = ['pending', 'processing', 'done', 'cancelled'];
function ptOrdRows(?int $accId, int $limit = 600): array {
    $w = $accId ? ' WHERE x.account_id = ' . $accId : '';
    $out = [];
    foreach (db()->query("SELECT x.*, a.email FROM pt_topups x LEFT JOIN pt_accounts a ON a.id = x.account_id$w ORDER BY x.id DESC LIMIT $limit")->fetchAll() as $t) {
        $st = $t['status'] === 'paid' ? 'done' : ($t['status'] === 'pending' ? 'pending' : 'cancelled');
        $tb = $t['then_buy'] ? json_decode((string)$t['then_buy'], true) : null;   // 11.33: đơn gán gói / nạp rồi mua gói → hiện tên gói
        $title = is_array($tb) && !empty($tb['plan_id']) && ($pl = ptPlan((int)$tb['plan_id'])) ? $pl['name'] . (isset($tb['price']) ? ' · gán bởi quản trị' : ' · nạp rồi mua') : 'Nạp ví';
        $out[] = ['type' => 'topup', 'id' => (int)$t['id'], 'no' => $t['code'], 'title' => $title, 'amount' => (int)($t['status'] === 'paid' ? $t['paid'] : $t['amount']), 'fee' => (int)($t['fee'] ?? 0),
            'status' => $st, 'raw' => $t['status'], 'method' => $t['method'], 'reported_at' => iso($t['reported_at'] ?? null), 'report_note' => $t['report_note'] ?? null, 'note' => $t['note'], 'expires_at' => $t['status'] === 'pending' ? ptOrderDeadline($t) : null,
            'account_id' => (int)$t['account_id'], 'email' => $t['email'], 'created_at' => iso($t['created_at']), 'done_at' => iso($t['paid_at']), '_t' => $t['created_at']];
    }
    foreach (db()->query("SELECT x.*, a.email FROM pt_orders x LEFT JOIN pt_accounts a ON a.id = x.account_id$w ORDER BY x.id DESC LIMIT $limit")->fetchAll() as $o)
        $out[] = ['type' => 'plan', 'id' => (int)$o['id'], 'no' => $o['trade_no'], 'title' => (string)$o['plan_name'], 'amount' => (int)$o['paid'], 'status' => 'done', 'raw' => $o['kind'], 'method' => 'balance',
            'period' => $o['period'], 'kind' => $o['kind'], 'discount' => (int)($o['discount'] ?? 0), 'coupon' => $o['coupon'] ?? null, 'credit' => (int)$o['credit'], 'price' => (int)$o['price'],
            'account_id' => (int)$o['account_id'], 'email' => $o['email'], 'created_at' => iso($o['created_at']), 'done_at' => iso($o['created_at']), '_t' => $o['created_at']];
    foreach (db()->query("SELECT x.*, a.email FROM pt_shop_orders x LEFT JOIN pt_accounts a ON a.id = x.account_id$w ORDER BY x.id DESC LIMIT $limit")->fetchAll() as $o)
        $out[] = ['type' => 'shop', 'id' => (int)$o['id'], 'no' => $o['trade_no'], 'title' => $o['product_name'] . ((int)$o['qty'] > 1 ? ' ×' . $o['qty'] : ''), 'amount' => (int)$o['total'],
            'status' => ['pending' => 'processing', 'done' => 'done'][$o['status']] ?? 'cancelled', 'raw' => $o['status'], 'method' => 'balance', 'note' => $o['note'],
            'account_id' => (int)$o['account_id'], 'email' => $o['email'], 'created_at' => iso($o['created_at']), 'done_at' => iso($o['done_at']), '_t' => $o['created_at']];
    usort($out, fn($a, $b) => strcmp((string)$b['_t'], (string)$a['_t']));
    return $out;
}
/** lọc + đếm + phân trang danh sách đơn gộp */
function ptOrdPage(array $rows, bool $admin): array {
    $st = (string)($_GET['status'] ?? ''); $type = (string)($_GET['type'] ?? ''); $q = mb_strtolower(trim((string)($_GET['q'] ?? '')));
    $page = max(1, (int)($_GET['page'] ?? 1)); $per = 20;
    if (in_array($type, ['topup', 'plan', 'shop'], true)) $rows = array_values(array_filter($rows, fn($r) => $r['type'] === $type));
    if ($q !== '') $rows = array_values(array_filter($rows, fn($r) => str_contains(mb_strtolower($r['no'] . ' ' . $r['title'] . ' ' . ($admin ? $r['email'] : '')), $q)));
    $counts = array_fill_keys(PT_ORD_STATUS, 0); foreach ($rows as $r) $counts[$r['status']]++;
    $reported = count(array_filter($rows, fn($r) => $r['status'] === 'pending' && !empty($r['reported_at'])));
    if ($st === 'reported') $rows = array_values(array_filter($rows, fn($r) => $r['status'] === 'pending' && !empty($r['reported_at'])));
    elseif (in_array($st, PT_ORD_STATUS, true)) $rows = array_values(array_filter($rows, fn($r) => $r['status'] === $st));
    $slice = array_map(function ($r) use ($admin) { unset($r['_t']); if (!$admin) unset($r['email'], $r['account_id']); return $r; }, array_slice($rows, ($page - 1) * $per, $per));
    return ['total' => count($rows), 'per' => $per, 'counts' => $counts + ['reported' => $reported], 'orders' => $slice];
}
function ptOrdersRoute(string $action): void {
    switch ($action) {
    case 'pt_order_list':
        $a = ptRequire(); session_write_close_compat();
        out(ptOrdPage(ptOrdRows((int)$a['id']), false));

    case 'pt_topup_report':   // khách bấm "Tôi đã thanh toán" → báo admin (Telegram + đánh dấu trong danh sách đơn)
        $a = ptRequire(); requirePost(); ptRate('report:' . $a['id'], 4);
        $s = db()->prepare("SELECT * FROM pt_topups WHERE id = ? AND account_id = ?"); $s->execute([int_in('id'), $a['id']]); $t = $s->fetch();
        if (!$t) fail('Không có đơn này.', 404);
        if ($t['status'] === 'paid') out(['ok' => true, 'topup' => ptTopupOut($t)]);
        if ($t['status'] !== 'pending') fail('Đơn đã huỷ hoặc hết hạn — tạo lệnh nạp mới.');
        if (!empty($t['reported_at']) && strtotime($t['reported_at'] . ' UTC') > time() - 600) fail('Bạn vừa báo rồi — quản trị viên đang kiểm tra, vui lòng đợi ít phút.', 429);
        $note = mb_substr(trim((string)(input()['note'] ?? '')), 0, 300) ?: null;
        db()->prepare('UPDATE pt_topups SET reported_at = ?, report_note = ? WHERE id = ?')->execute([lnow(), $note, $t['id']]);
        ptAdminTg("💸 Khách báo ĐÃ THANH TOÁN: {$a['email']}\nĐơn {$t['code']} · " . ptMoney((int)$t['amount']) . ' · ' . $t['method'] . ($note ? "\n“{$note}”" : '') . "\nKiểm tra tiền về rồi duyệt ở trang quản trị → Đơn hàng.", true);
        $s->execute([$t['id'], $a['id']]);
        out(['ok' => true, 'topup' => ptTopupOut($s->fetch())]);
    }
}
function ptOrdersAdminRoute(string $action): void {
    switch ($action) {
    case 'admin_pt_order_list':
        session_write_close_compat();
        out(ptOrdPage(ptOrdRows(null, 2000), true));
    }
}
