<?php
// Bill check (manager only): match the order IDs a dealer billed against the panel, add up the buying, compare with the bill and explain the difference.
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/orders_lib.php';
require __DIR__ . '/includes/ops_lib.php';
require_once __DIR__ . '/includes/bill_check_lib.php';
$user = require_admin();
$pdo = db();

$parties = $pdo->query('SELECT id, name FROM parties ORDER BY is_active DESC, name')->fetchAll();
$zaid = 0;
foreach ($parties as $p) {
    if (stripos($p['name'], 'zaid') !== false) {
        $zaid = (int)$p['id'];
        break;
    }
}
$partyId = (int)($_POST['party_id'] ?? $zaid);
$text = (string)($_POST['ids'] ?? '');
$totalIn = trim((string)($_POST['bill_total'] ?? ''));
$fromIn = (string)($_POST['from'] ?? '');
$toIn = (string)($_POST['to'] ?? '');
$res = null;
$fileInfo = null;
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        $entries = bc_parse_text($text);
        if (!empty($_FILES['sheet']) && $_FILES['sheet']['error'] === UPLOAD_ERR_OK) {
            $rows = read_sheet_rows($_FILES['sheet']['tmp_name'], (string)$_FILES['sheet']['name']);
            $fileInfo = bc_parse_rows($rows);
            $entries = array_merge($fileInfo['entries'], $entries);
        }
        if (!$entries) {
            throw new RuntimeException('Paste the order IDs the dealer sent, or upload his bill file.');
        }
        if (count($entries) > 3000) {
            throw new RuntimeException('More than 3000 IDs: check the file.');
        }
        $chk = $pdo->prepare('SELECT COUNT(*) FROM parties WHERE id = ?');
        $chk->execute([$partyId]);
        if (!(int)$chk->fetchColumn()) {
            throw new RuntimeException('Choose the dealer.');
        }
        $bt = $totalIn !== '' ? (float)preg_replace('/[^0-9.\-]/', '', $totalIn) : null;
        $res = bc_analyse($pdo, $partyId, $entries, $bt, $fromIn, $toIn);
    } catch (RuntimeException $ex) {
        $err = $ex->getMessage();
    }
}
$dealerName = '';
foreach ($parties as $p) {
    if ((int)$p['id'] === $partyId) {
        $dealerName = $p['name'];
    }
}
$kindLabel = ['ok' => ['OK', 'tag-ok'], 'price' => ['Amount differs', 'tag-warn'], 'refunded' => ['Refunded', 'tag-bad'], 'unset' => ['Dealer not set', 'tag-warn'], 'other' => ['Other dealer', 'tag-warn'],
              'empty' => ['No pieces', 'tag-warn'], 'missing' => ['Not in panel', 'tag-bad'], 'same' => ['Same order', 'tag-info']];

$pageTitle = 'Bill check';
$active = 'billing';
$extraCss = 'assets/pages.css';
require __DIR__ . '/includes/header.php';
?>
<style>
.bc3{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));margin:0 0 16px}
.bc3 .stat{min-width:0}
.bcr{padding:10px 0;border-top:1px solid var(--line)}
.bcr:first-child{border-top:0}
.bcr .t{display:flex;justify-content:space-between;gap:10px;font-weight:700;flex-wrap:wrap}
</style>
<p style="margin:-8px 0 16px"><a href="billing.php" class="mini" style="text-decoration:none">&larr; Billing</a></p>

<section class="card">
  <h2>Check a dealer's bill</h2>
  <?php if ($err !== ''): ?><div class="hint" style="color:#B42318;margin:0 0 10px"><?= e($err) ?></div><?php endif; ?>
  <form method="post" enctype="multipart/form-data" autocomplete="off">
    <?= csrf_field() ?>
    <div class="field"><label for="party_id">Dealer</label><select id="party_id" name="party_id"><?php foreach ($parties as $p): ?><option value="<?= (int)$p['id'] ?>"<?= (int)$p['id'] === $partyId ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="ids">Order IDs the dealer sent (one under the other, or separated by commas)</label><textarea id="ids" name="ids" rows="6" placeholder="295&#10;298&#10;299 ..." style="width:100%"><?= e($text) ?></textarea>
      <div class="hint">Our order numbers (like 295 or #0295) or Shiprocket order IDs / AWBs, all work.</div></div>
    <div class="field"><label for="sheet">Or upload his bill (.xls, .xlsx, .csv), optional</label><input id="sheet" name="sheet" type="file" accept=".xls,.xlsx,.csv" style="width:100%">
      <div class="hint">If the file has a column of order IDs and a column of amounts (for example "Order ID" and "Amount"), every order is compared one by one. A file with only IDs also works.</div></div>
    <div class="field"><label for="bill_total">Bill total written by the dealer (₹)</label><input id="bill_total" name="bill_total" type="text" inputmode="decimal" value="<?= e($totalIn) ?>"></div>
    <div class="field"><label>Look for orders he did not list: from / to (optional)</label>
      <div style="display:flex;gap:10px;flex-wrap:wrap"><input name="from" type="date" value="<?= e($fromIn) ?>"><input name="to" type="date" value="<?= e($toIn) ?>"></div>
      <div class="hint">Empty = from the first to the last order in his list.</div></div>
    <button class="btn btn-accent" type="submit">Check</button>
  </form>
</section>

<?php if ($res): $billed = $res['billed']; ?>
<?php if ($fileInfo): ?><div class="hint" style="margin:12px 0">File read: order ID from "<?= e($fileInfo['idName']) ?>"<?= $fileInfo['hasAmounts'] ? ', amount from "' . e($fileInfo['amtName']) . '"' : ', no amount column found (only the IDs were used)' ?>.</div><?php endif; ?>

<h3 style="margin:18px 0 8px;font-size:17px">The answer, in simple words</h3>
<div class="bc3">
  <div class="stat"><div class="k"><?= e($dealerName) ?> bill</div><div class="v"><?= $billed === null ? '-' : e(inr($billed)) ?></div><div class="mini"><?= $res['billed_source'] === 'typed' ? 'the total you typed' : ($billed === null ? 'type the bill total to compare' : 'sum of the amounts in his file') ?> · <?= (int)$res['distinct'] ?> order ID<?= $res['distinct'] === 1 ? '' : 's' ?></div></div>
  <div class="stat"><div class="k">Our buying (panel)</div><div class="v pos"><?= e(inr($res['mine_counted'])) ?></div><div class="mini">pieces of <?= e($dealerName) ?> in <?= (int)$res['matched'] ?> matched order<?= $res['matched'] === 1 ? '' : 's' ?>, pieces x buying price</div></div>
  <div class="stat"><div class="k">Difference</div><div class="v" style="<?= $res['diff'] !== null && abs($res['diff']) > 0.5 ? 'color:#B42318' : '' ?>"><?= $res['diff'] === null ? '-' : e(($res['diff'] > 0 ? '+' : '') . inr($res['diff'])) ?></div><div class="mini"><?= $res['diff'] === null ? '' : ($res['diff'] > 0.5 ? 'the dealer\'s bill is higher than our buying' : ($res['diff'] < -0.5 ? 'the dealer\'s bill is lower than our buying' : 'matches')) ?></div></div>
</div>

<?php if ($res['diff'] !== null): ?>
<section class="card">
  <h2><?= $res['diff'] > 0.5 ? 'Why ' . e($dealerName) . ' billed more than we count' : ($res['diff'] < -0.5 ? 'Why ' . e($dealerName) . ' billed less than we count' : 'The bill matches') ?></h2>
  <?php if (abs($res['diff']) <= 0.5): ?><p style="margin:0">The bill and the panel buying are the same.</p><?php else: ?>
  <?php foreach ($res['reasons'] as [$key, $title, $amt, $cnt, $txt]): if ($key !== 'left' && abs($amt) < 0.005) { continue; } ?>
  <div class="bcr"><div class="t"><span><?= $key === 'left' ? '❓ ' : '• ' ?><?= e($title) ?><?= $cnt ? ' <span class="mini">(' . (int)$cnt . ')</span>' : '' ?></span><span><?= e(($amt > 0 ? '+' : '') . inr($amt)) ?></span></div><div class="mini"><?= e($txt) ?></div></div>
  <?php endforeach; ?>
  <div class="bcr"><div class="t"><span>Total difference</span><span><?= e(($res['diff'] > 0 ? '+' : '') . inr($res['diff'])) ?></span></div></div>
  <?php endif; ?>
  <?php if ($res['dup_count'] > 0 && $res['dup_amount'] == 0.0): ?><div class="hint" style="margin-top:10px"><?= (int)$res['dup_count'] ?> ID(s) were listed more than once.</div><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($res['absent']): ?>
<section class="card" style="margin-top:16px">
  <h2>Orders in the panel that he did NOT list</h2>
  <p style="margin:0 0 8px"><?= count($res['absent']) ?> order<?= count($res['absent']) === 1 ? '' : 's' ?> with <?= e($dealerName) ?>'s pieces between <?= e(date('d M', strtotime($res['range'][0]))) ?> and <?= e(date('d M Y', strtotime($res['range'][1]))) ?>, buying <b><?= e(inr($res['absent_total'])) ?></b>. If he forgot them, his next bill should include them. These are <b>not</b> in the numbers above.</p>
  <div style="overflow-x:auto"><table class="tbl"><thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Status</th><th style="text-align:right">Pieces</th><th style="text-align:right">Buying</th></tr></thead><tbody>
    <?php foreach ($res['absent'] as $a): ?><tr><td><a href="order_view.php?id=<?= (int)$a['order_id'] ?>"><?= e(order_no($a['order_id'])) ?></a></td><td><?= e(date('d M', strtotime($a['date']))) ?></td><td><?= e($a['name']) ?></td><td><?= e(status_label($a['status'])) ?></td><td style="text-align:right"><?= (int)$a['pcs'] ?></td><td style="text-align:right"><?= e(inr($a['buy'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>

<section class="card" style="margin-top:16px">
  <h2>Order by order</h2>
  <div style="overflow-x:auto"><table class="tbl"><thead><tr><th>His ID</th><th>Panel order</th><th>Status</th><th style="text-align:right">Our buying</th><?php if ($res['has_amounts']): ?><th style="text-align:right">His amount</th><th style="text-align:right">Difference</th><?php endif; ?><th>What we see</th></tr></thead><tbody>
    <?php foreach ($res['rows'] as $r): [$kl, $kc] = $kindLabel[$r['kind']] ?? ['', '']; ?>
    <tr><td><?= e($r['ref']) ?><?= $r['times'] > 1 ? '<div class="mini">x' . (int)$r['times'] . '</div>' : '' ?></td>
      <td><?php if ($r['order_id']): ?><a href="order_view.php?id=<?= (int)$r['order_id'] ?>"><?= e(order_no($r['order_id'])) ?></a><div class="mini"><?= e($r['date'] !== '' ? date('d M', strtotime($r['date'])) : '') ?> <?= e($r['name']) ?></div><?php else: ?>-<?php endif; ?></td>
      <td><?= $r['status'] !== '' ? e(status_label($r['status'])) : '-' ?></td>
      <td style="text-align:right"><?= $r['order_id'] && $r['kind'] !== 'same' ? e(inr($r['mine'])) . '<div class="mini">' . (int)$r['pcs'] . ' pc</div>' : '-' ?></td>
      <?php if ($res['has_amounts']): ?><td style="text-align:right"><?= $r['bill'] !== null ? e(inr($r['bill'])) : '-' ?></td><td style="text-align:right"><?= $r['delta'] !== null ? e(($r['delta'] > 0 ? '+' : '') . inr($r['delta'])) : '' ?></td><?php endif; ?>
      <td><span class="tag <?= e($kc) ?>"><?= e($kl) ?></span> <?= e($r['note']) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
