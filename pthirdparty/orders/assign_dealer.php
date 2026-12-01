<?php
// Set the dealer for products that have none, by category (manager only). Undo is kept for every run.
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/ops_lib.php';
require_once __DIR__ . '/includes/assign_dealer_lib.php';
$user = require_admin();
$pdo = db();
assign_dealer_ensure($pdo); // (outside any transaction)

$parties = $pdo->query('SELECT id, name FROM parties WHERE is_active = 1 ORDER BY name')->fetchAll();
$zaid = 0;
foreach ($parties as $p) {
    if (strtolower(trim($p['name'])) === 'zaid') {
        $zaid = (int)$p['id'];
        break;
    }
}
if ($zaid === 0) {
    foreach ($parties as $p) {
        if (stripos($p['name'], 'zaid') !== false) {
            $zaid = (int)$p['id'];
            break;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'assign') {
            $r = assign_dealer_apply($pdo, $user, (int)($_POST['party_id'] ?? 0), (array)($_POST['cats'] ?? []));
            flash('ok', $r['dealer'] . ' is now the dealer of ' . $r['products'] . ' product' . ($r['products'] === 1 ? '' : 's') . ' and ' . $r['items'] . ' order line' . ($r['items'] === 1 ? '' : 's') . ' (' . $r['orders'] . ' orders). It can be undone below.');
        } elseif ($action === 'undo') {
            $r = assign_dealer_undo($pdo, $user, (int)($_POST['id'] ?? 0));
            flash('ok', 'Undone: ' . $r['products'] . ' product(s) and ' . $r['items'] . ' order line(s) are "dealer not set" again.');
        }
    } catch (RuntimeException $ex) {
        flash('error', $ex->getMessage());
    }
    redirect('assign_dealer.php');
}

$partyId = (int)($_GET['party'] ?? $zaid);
$cats = assign_dealer_categories($pdo, $partyId);
$logs = $pdo->query('SELECT l.id, l.created_at, l.categories, l.products, l.items, l.undone_at, p.name AS dealer FROM assign_dealer_log l LEFT JOIN parties p ON p.id = l.party_id ORDER BY l.id DESC LIMIT 10')->fetchAll();
$totProducts = array_sum(array_column($cats, 'products'));

$pageTitle = 'Set dealer in bulk';
$active = 'products';
$extraCss = 'assets/pages.css';
require __DIR__ . '/includes/header.php';
?>
<p style="margin:-8px 0 16px"><a href="products.php" class="mini" style="text-decoration:none">&larr; Products</a> · <a href="orders.php" class="mini" style="text-decoration:none">Orders</a></p>
<section class="card">
  <h2>Set the dealer of products that have none</h2>
  <p style="margin:0 0 12px">Pick the categories and the dealer. Every product in them that has <b>no dealer</b> gets this dealer, and so do its older order lines that were saved with no dealer. Then "Dealer not set buying" on the Orders page moves to that dealer. Products that already have a dealer are not changed.</p>
  <?php if (!$cats): ?><div class="empty">Every product already has a dealer.</div><?php else: ?>
  <form method="post" id="adform" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="action" value="assign">
    <div class="field"><label for="party_id">Dealer</label>
      <select id="party_id" name="party_id"><?php foreach ($parties as $p): ?><option value="<?= (int)$p['id'] ?>"<?= (int)$p['id'] === $partyId ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select>
      <?php if ($zaid === 0): ?><div class="hint">No dealer called Zaid was found. Choose the dealer.</div><?php endif; ?></div>
    <div style="overflow-x:auto"><table class="tbl"><thead><tr><th></th><th>Category</th><th style="text-align:right">Products without dealer</th><th style="text-align:right">Order lines</th><th style="text-align:right">Pieces</th><th style="text-align:right">Buying</th></tr></thead><tbody>
      <?php foreach ($cats as $c => $v): ?>
      <tr><td><input type="checkbox" name="cats[]" value="<?= e($c) ?>" data-p="<?= (int)$v['products'] ?>" data-l="<?= (int)$v['lines'] ?>" data-q="<?= (int)$v['pieces'] ?>"<?= assign_dealer_is_perfume($c) ? ' checked' : '' ?>></td>
        <td><?= e($c) ?></td><td style="text-align:right"><?= (int)$v['products'] ?></td><td style="text-align:right"><?= (int)$v['lines'] ?></td><td style="text-align:right"><?= (int)$v['pieces'] ?></td><td style="text-align:right"><?= e(inr($v['buying'])) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <div class="hint" style="margin:8px 0">Categories whose name says perfume are ticked already. Tick or untick as you like. "Order lines / Pieces / Buying" are what moves from "Dealer not set" (refunded orders are not counted).</div>
    <button class="btn btn-accent" type="submit" id="adbtn">Set the dealer</button>
  </form>
  <script>
  (function () {
    var f = document.getElementById('adform');
    f.addEventListener('submit', function (ev) {
      var p = 0, l = 0, q = 0, n = 0;
      f.querySelectorAll('input[name="cats[]"]:checked').forEach(function (c) { p += +c.dataset.p; l += +c.dataset.l; q += +c.dataset.q; n++; });
      if (n === 0) { alert('Tick at least one category.'); ev.preventDefault(); return; }
      var d = f.querySelector('#party_id'); var name = d.options[d.selectedIndex].text;
      if (!confirm('Make ' + name + ' the dealer of ' + p + ' product(s) and ' + l + ' order line(s) (' + q + ' pieces) in ' + n + ' categor' + (n === 1 ? 'y' : 'ies') + '?\n\nYou can undo it afterwards on this page.')) { ev.preventDefault(); return; }
      setTimeout(function () { document.getElementById('adbtn').disabled = true; }, 0);
    });
  })();
  </script>
  <?php endif; ?>
</section>

<?php if ($logs): ?>
<section class="card" style="margin-top:16px">
  <h2>Earlier runs</h2>
  <?php foreach ($logs as $l): ?>
  <div class="ent" style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;padding:9px 0;border-top:1px dashed var(--line)">
    <div><?= e(date('d M Y H:i', strtotime($l['created_at']))) ?> · <b><?= e($l['dealer'] ?? '?') ?></b> · <?= (int)$l['products'] ?> product(s), <?= (int)$l['items'] ?> order line(s)<span class="mini" style="display:block"><?= e($l['categories']) ?><?= $l['undone_at'] ? ' · undone ' . e(date('d M H:i', strtotime($l['undone_at']))) : '' ?></span></div>
    <?php if (!$l['undone_at']): ?><form method="post" onsubmit="return confirm('Undo this run? The products and lines it changed go back to no dealer (only if they still have this dealer).');"><?= csrf_field() ?><input type="hidden" name="action" value="undo"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><button class="btn btn-ghost btn-sm" type="submit">Undo</button></form><?php endif; ?>
  </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
