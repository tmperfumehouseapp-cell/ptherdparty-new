<?php
// Bulk "set the dealer" for products that have none (manager only): the product gets the dealer, and so do its older order lines that were saved
// with no dealer, so "Dealer not set buying" on the Orders page moves to that dealer. Every run is logged and can be undone.
require_once __DIR__ . '/ops_lib.php';
require_once __DIR__ . '/vendor_lib.php';

function assign_dealer_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS assign_dealer_log (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_by INT UNSIGNED NULL,
                party_id INT UNSIGNED NOT NULL,
                categories VARCHAR(500) NULL,
                products INT NOT NULL DEFAULT 0,
                items INT NOT NULL DEFAULT 0,
                payload LONGTEXT NULL,
                undone_at DATETIME NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (PDOException $e) {
        throw new RuntimeException('Could not prepare the bulk dealer log.');
    }
    $done = true;
}

const AD_CAT = "COALESCE(NULLIF(TRIM(p.category), ''), '(no category)')";

/** Categories of the products that have no dealer: [category => [products, lines, pieces, buying]], most products first. */
function assign_dealer_categories(PDO $pdo, int $partyId): array
{
    $out = [];
    foreach ($pdo->query('SELECT ' . AD_CAT . ' AS c, COUNT(*) AS n FROM products p WHERE p.party_id IS NULL GROUP BY c')->fetchAll() as $r) {
        $out[(string)$r['c']] = ['products' => (int)$r['n'], 'lines' => 0, 'pieces' => 0, 'buying' => 0.0];
    }
    $q = $pdo->prepare(
        'SELECT ' . AD_CAT . ' AS c, COUNT(*) AS n, COALESCE(SUM(oi.qty), 0) AS pcs, COALESCE(SUM(oi.qty * oi.base_price), 0) AS buy
         FROM order_items oi JOIN products p ON p.id = oi.product_id JOIN orders o ON o.id = oi.order_id
         WHERE oi.party_id IS NULL AND (p.party_id IS NULL OR p.party_id = ?) AND o.status <> \'refunded\' GROUP BY c'
    );
    $q->execute([$partyId]);
    foreach ($q->fetchAll() as $r) {
        $c = (string)$r['c'];
        $out[$c] = $out[$c] ?? ['products' => 0, 'lines' => 0, 'pieces' => 0, 'buying' => 0.0];
        $out[$c]['lines'] = (int)$r['n'];
        $out[$c]['pieces'] = (int)$r['pcs'];
        $out[$c]['buying'] = (float)$r['buy'];
    }
    uasort($out, static fn($a, $b) => [$b['pieces'], $b['products']] <=> [$a['pieces'], $a['products']]);
    return $out;
}

/** Categories whose name says perfume (pre-ticked on the page; the manager can untick or tick others). */
function assign_dealer_is_perfume(string $cat): bool
{
    return (bool)preg_match('/perfume|parfum|fragrance|attar|scent|\boud\b|cologne|body\s*spray/i', $cat);
}

/** Runs it. $cats = category names as shown. Returns ['products', 'items', 'orders', 'log']. */
function assign_dealer_apply(PDO $pdo, array $user, int $partyId, array $cats): array
{
    assign_dealer_ensure($pdo); // (outside any transaction)
    $cats = array_values(array_unique(array_map('strval', $cats)));
    if (!$cats) {
        throw new RuntimeException('Tick at least one category.');
    }
    $chk = $pdo->prepare('SELECT name FROM parties WHERE id = ?');
    $chk->execute([$partyId]);
    $pname = $chk->fetchColumn();
    if ($pname === false) {
        throw new RuntimeException('Choose the dealer.');
    }
    $in = implode(',', array_fill(0, count($cats), '?'));
    $res = ['products' => 0, 'items' => 0, 'orders' => 0, 'log' => 0, 'dealer' => (string)$pname];
    in_tx($pdo, function () use ($pdo, $user, $partyId, $cats, $in, &$res) {
        $p = $pdo->prepare('SELECT p.id FROM products p WHERE p.party_id IS NULL AND ' . AD_CAT . " IN ($in)");
        $p->execute($cats);
        $pids = array_map('intval', $p->fetchAll(PDO::FETCH_COLUMN));
        $i = $pdo->prepare(
            'SELECT oi.id, oi.order_id FROM order_items oi JOIN products p ON p.id = oi.product_id
             WHERE oi.party_id IS NULL AND (p.party_id IS NULL OR p.party_id = ?) AND ' . AD_CAT . " IN ($in)"
        );
        $i->execute(array_merge([$partyId], $cats));
        $items = $i->fetchAll();
        $itemIds = array_map(static fn($r) => (int)$r['id'], $items);
        $orders = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], $items)));
        foreach (array_chunk($pids, 400) as $ch) {
            $pdo->prepare('UPDATE products SET party_id = ? WHERE party_id IS NULL AND id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')')->execute(array_merge([$partyId], $ch));
        }
        foreach (array_chunk($itemIds, 400) as $ch) {
            $pdo->prepare('UPDATE order_items SET party_id = ? WHERE party_id IS NULL AND id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')')->execute(array_merge([$partyId], $ch));
        }
        foreach ($orders as $oid) { // the money held for each vendor follows the new split of the order
            sync_order_holds($pdo, (int)$user['id'], $oid);
        }
        $pdo->prepare('INSERT INTO assign_dealer_log (created_by, party_id, categories, products, items, payload) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([(int)$user['id'], $partyId, mb_substr(implode(', ', $cats), 0, 500), count($pids), count($itemIds), json_encode(['products' => $pids, 'items' => $itemIds, 'orders' => $orders])]);
        $res['log'] = (int)$pdo->lastInsertId();
        $res['products'] = count($pids);
        $res['items'] = count($itemIds);
        $res['orders'] = count($orders);
    });
    return $res;
}

/** Puts back what one run changed (only rows that still have that dealer). Returns the number of products and lines restored. */
function assign_dealer_undo(PDO $pdo, array $user, int $logId): array
{
    assign_dealer_ensure($pdo);
    $out = ['products' => 0, 'items' => 0];
    in_tx($pdo, function () use ($pdo, $user, $logId, &$out) {
        $st = $pdo->prepare('SELECT party_id, payload, undone_at FROM assign_dealer_log WHERE id = ? FOR UPDATE');
        $st->execute([$logId]);
        $row = $st->fetch();
        if (!$row) {
            throw new RuntimeException('That run was not found.');
        }
        if ($row['undone_at'] !== null) {
            throw new RuntimeException('That run was already undone.');
        }
        $d = json_decode((string)$row['payload'], true) ?: [];
        $party = (int)$row['party_id'];
        foreach (array_chunk(array_map('intval', $d['products'] ?? []), 400) as $ch) {
            $u = $pdo->prepare('UPDATE products SET party_id = NULL WHERE party_id = ? AND id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')');
            $u->execute(array_merge([$party], $ch));
            $out['products'] += $u->rowCount();
        }
        foreach (array_chunk(array_map('intval', $d['items'] ?? []), 400) as $ch) {
            $u = $pdo->prepare('UPDATE order_items SET party_id = NULL WHERE party_id = ? AND id IN (' . implode(',', array_fill(0, count($ch), '?')) . ')');
            $u->execute(array_merge([$party], $ch));
            $out['items'] += $u->rowCount();
        }
        foreach ((array)($d['orders'] ?? []) as $oid) {
            sync_order_holds($pdo, (int)$user['id'], (int)$oid);
        }
        $pdo->prepare('UPDATE assign_dealer_log SET undone_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $logId]);
    });
    return $out;
}
