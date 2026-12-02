<?php
// Bill check (manager only): a dealer sends a bill for a list of order IDs. This matches every ID to the panel, adds up the buying the panel has for
// that dealer on those orders, compares it with the bill total and explains the difference in plain words.
require_once __DIR__ . '/ops_lib.php';
require_once __DIR__ . '/delivered_lib.php';

/** Order IDs typed or pasted (one per line, or separated by commas, spaces, semicolons). Returns [[ref, amount|null, row], ...] (row 0 = typed). */
function bc_parse_text(string $text): array
{
    $out = [];
    foreach (preg_split('/[\s,;|]+/', $text) as $t) {
        $t = dl_norm((string)$t);
        if ($t !== '' && preg_match('/^[#A-Za-z0-9\-_.\/]+$/', $t)) {
            $out[] = ['ref' => ltrim($t, '#'), 'amount' => null, 'row' => 0];
        }
    }
    return $out;
}

/** Reads a bill / list file (rows from read_sheet_rows): the order ID column and, when there is one, the amount column. */
function bc_parse_rows(array $rows): array
{
    $norm = static function ($h): string {
        $h = strtolower(trim(str_replace("\xEF\xBB\xBF", '', (string)$h)));
        $h = preg_replace('/\([^)]*\)|[₹$]/u', ' ', $h);
        return trim(preg_replace('/[\s_.]+/', ' ', $h));
    };
    $head = array_map($norm, $rows[0] ?? []);
    $idCol = null;
    foreach ($head as $i => $h) {
        if (preg_match('/^((shiprocket|channel|sr|our|panel) )?order( id| no| number| ref)?$|^(order|ref|reference) (id|no|number)$|^awb( code| no| number)?$|^tracking( id| no| number)?$/', $h)) {
            $idCol = $i;
            break;
        }
    }
    $hasHeader = $idCol !== null;
    $amtCol = null;
    if ($hasHeader) {
        foreach (['bill amount', 'billed amount', 'line total', 'total amount', 'amount', 'total', 'order total', 'buying amount', 'buying', 'price', 'value', 'rate'] as $n) {
            $k = array_search($n, $head, true);
            if ($k !== false && $k !== $idCol) {
                $amtCol = $k;
                break;
            }
        }
    }
    $start = $hasHeader ? 1 : 0;
    $idCol = $idCol ?? 0;
    if (!$hasHeader && isset($rows[0][1]) && preg_match('/^[\d,\s.₹]+$/u', (string)$rows[0][1])) {
        $amtCol = 1; // no header: A order ID, B amount
    }
    $out = [];
    for ($i = $start; $i < count($rows); $i++) {
        $ref = ltrim(dl_norm((string)($rows[$i][$idCol] ?? '')), '#');
        if ($ref === '' || !preg_match('/\d/', $ref)) {
            continue; // blank or a total / note row
        }
        $amt = null;
        if ($amtCol !== null) {
            $raw = preg_replace('/[^0-9.\-]/', '', (string)($rows[$i][$amtCol] ?? ''));
            $amt = $raw === '' || $raw === '-' ? null : (float)$raw;
        }
        $out[] = ['ref' => $ref, 'amount' => $amt, 'row' => $i + 1];
    }
    return ['entries' => $out, 'hasAmounts' => $amtCol !== null, 'idName' => $hasHeader ? (string)($rows[0][$idCol] ?? '') : 'column A', 'amtName' => $amtCol !== null && $hasHeader ? (string)($rows[0][$amtCol] ?? '') : ($amtCol !== null ? 'column B' : '')];
}

/**
 * The check. $entries: [[ref, amount|null, row]]. $billTotal: the total the dealer wrote (null = use the sum of the amounts in the file).
 * $from / $to: the dates used to look for the dealer's panel orders that are NOT in the list ('' = from the first to the last matched order).
 */
function bc_analyse(PDO $pdo, int $partyId, array $entries, ?float $billTotal, string $from = '', string $to = ''): array
{
    $hasSr = function_exists('orders_has_sr_id') ? orders_has_sr_id($pdo) : false;
    $hasSrTable = dl_has_table($pdo, 'sr_status');
    // 1. one line per distinct ID; repeats are remembered
    $uniq = [];
    $dupAmount = 0.0;
    $dupCount = 0;
    $dupRefs = [];
    foreach ($entries as $e) {
        $k = $e['ref'];
        if (!isset($uniq[$k])) {
            $uniq[$k] = ['ref' => $k, 'bill' => $e['amount'], 'bill_all' => $e['amount'], 'times' => 1, 'rows' => [$e['row']]];
        } else {
            $uniq[$k]['times']++;
            $uniq[$k]['rows'][] = $e['row'];
            if ($e['amount'] !== null) {
                $uniq[$k]['bill_all'] = ($uniq[$k]['bill_all'] ?? 0.0) + $e['amount']; // 'bill' stays the first line: the order is compared once, the repeats are the "listed twice" reason
                $uniq[$k]['bill'] = $uniq[$k]['bill'] ?? $e['amount'];
            }
        }
    }
    $mineQ = $pdo->prepare(
        "SELECT COALESCE(SUM(CASE WHEN oi.party_id = ? THEN oi.qty * oi.base_price END), 0) AS mine, COALESCE(SUM(CASE WHEN oi.party_id = ? THEN oi.qty END), 0) AS pcs,
                COALESCE(SUM(CASE WHEN oi.party_id IS NULL THEN oi.qty * oi.base_price END), 0) AS unset, COALESCE(SUM(CASE WHEN oi.party_id IS NULL THEN oi.qty END), 0) AS unset_pcs,
                COALESCE(SUM(CASE WHEN oi.party_id IS NOT NULL AND oi.party_id <> ? THEN oi.qty * oi.base_price END), 0) AS other
         FROM order_items oi WHERE oi.order_id = ?"
    );
    $metaQ = $pdo->prepare('SELECT id, order_date, status, customer_name FROM orders WHERE id = ?');
    $srQ = $hasSrTable ? $pdo->prepare('SELECT status FROM sr_status WHERE order_id = ?') : null;
    $rows = [];
    $seenOrders = [];
    $t = ['mine_all' => 0.0, 'mine_counted' => 0.0, 'refunded' => 0.0, 'unset' => 0.0, 'other' => 0.0, 'bill_file' => 0.0];
    $notFound = [];
    foreach ($uniq as $u) {
        $f = dl_find_order($pdo, [$u['ref']], $hasSr, true);
        $row = ['ref' => $u['ref'], 'bill' => $u['bill'], 'times' => $u['times'], 'order_id' => null, 'date' => '', 'status' => '', 'sr' => '', 'name' => '',
                'mine' => 0.0, 'pcs' => 0, 'unset' => 0.0, 'unset_pcs' => 0, 'other' => 0.0, 'kind' => '', 'note' => '', 'delta' => null, 'same_as' => null];
        if ($u['bill_all'] !== null) {
            $t['bill_file'] += $u['bill_all'] * 1.0;
        }
        if (!$f) {
            $row['kind'] = 'missing';
            $row['note'] = 'No order in the panel has this ID.';
            $notFound[] = $row;
            $rows[] = $row;
            continue;
        }
        $oid = (int)$f[0]['id'];
        if (isset($seenOrders[$oid])) { // two different IDs of the dealer point to the same panel order
            $row['kind'] = 'same';
            $row['order_id'] = $oid;
            $row['same_as'] = $seenOrders[$oid];
            $row['note'] = 'Same panel order as ' . $seenOrders[$oid] . ' (counted once in the panel).';
            $rows[] = $row;
            continue;
        }
        $seenOrders[$oid] = $u['ref'];
        $metaQ->execute([$oid]);
        $m = $metaQ->fetch() ?: [];
        $mineQ->execute([$partyId, $partyId, $partyId, $oid]);
        $c = $mineQ->fetch();
        $sr = '';
        if ($srQ) {
            $srQ->execute([$oid]);
            $sr = (string)($srQ->fetchColumn() ?: '');
        }
        $row['order_id'] = $oid;
        $row['date'] = (string)($m['order_date'] ?? '');
        $row['status'] = (string)($m['status'] ?? '');
        $row['sr'] = $sr;
        $row['name'] = (string)($m['customer_name'] ?? '');
        $row['mine'] = round((float)$c['mine'], 2);
        $row['pcs'] = (int)$c['pcs'];
        $row['unset'] = round((float)$c['unset'], 2);
        $row['unset_pcs'] = (int)$c['unset_pcs'];
        $row['other'] = round((float)$c['other'], 2);
        $refunded = $row['status'] === 'refunded';
        $t['mine_all'] += $row['mine'];
        if ($refunded) {
            $t['refunded'] += $row['mine'];
        } else {
            $t['mine_counted'] += $row['mine'];
        }
        $t['unset'] += $row['unset'];
        $t['other'] += $row['other'];
        $kind = 'ok';
        $note = '';
        if ($refunded) {
            $kind = 'refunded';
            $note = 'Refunded in the panel, so the panel does not count its buying. The dealer billed it.';
        } elseif ($row['mine'] <= 0.004 && $row['unset'] > 0.004) {
            $kind = 'unset';
            $note = 'The panel has these ' . $row['unset_pcs'] . ' piece(s) with "dealer not set", so nothing is counted for this dealer.';
        } elseif ($row['mine'] <= 0.004 && $row['other'] > 0.004) {
            $kind = 'other';
            $note = 'The panel has this order under another dealer.';
        } elseif ($row['mine'] <= 0.004) {
            $kind = 'empty';
            $note = 'The panel has no pieces of this dealer in this order.';
        } elseif ($u['bill'] !== null && abs($u['bill'] - $row['mine']) > 0.5) {
            $kind = 'price';
            $note = ($u['bill'] > $row['mine'] ? 'Dealer billed more than the panel buying' : 'Dealer billed less than the panel buying') . ' for this order.';
        }
        if ($row['unset'] > 0.004 && $kind !== 'unset') {
            $note .= ($note !== '' ? ' ' : '') . 'Also ' . $row['unset_pcs'] . ' piece(s) here have "dealer not set".';
        }
        if (in_array(strtolower($sr), ['canceled', 'cancelled'], true) || stripos($sr, 'rto') !== false) {
            $note .= ($note !== '' ? ' ' : '') . 'Shiprocket says: ' . $sr . '.';
        }
        if ($u['times'] > 1) {
            $note .= ($note !== '' ? ' ' : '') . 'Listed ' . $u['times'] . ' times by the dealer.';
            $dupCount += $u['times'] - 1;
            $dupRefs[] = $u['ref'];
        }
        $row['kind'] = $kind;
        $row['note'] = trim($note);
        $row['delta'] = $u['bill'] !== null ? round($u['bill'] - ($refunded ? 0.0 : $row['mine']), 2) : null;
        $rows[] = $row;
    }
    foreach ($uniq as $u) {
        if ($u['times'] > 1 && !in_array($u['ref'], $dupRefs, true) && !isset($seenOrders[$u['ref']])) {
            $dupCount += $u['times'] - 1; // a repeated ID that is not in the panel
        }
    }
    // billed once per distinct ID? (a repeated line with an amount makes the bill bigger than one line per order)
    if ($entries && array_sum(array_map(static fn($r) => $r['times'] - 1, $uniq)) > 0) {
        foreach ($uniq as $u) {
            if ($u['times'] > 1 && $u['bill_all'] !== null) {
                $dupAmount += $u['bill_all'] - (float)$u['bill'];
            }
        }
    }
    // 2. the dealer's orders in the panel that are not in the list
    $ids = array_keys($seenOrders);
    $dates = array_filter(array_column($rows, 'date'));
    $dFrom = valid_date($from) ?? ($dates ? min($dates) : '');
    $dTo = valid_date($to) ?? ($dates ? max($dates) : '');
    $absent = [];
    if ($dFrom !== '' && $dTo !== '') {
        $q = $pdo->prepare(
            "SELECT o.id, o.order_date, o.status, o.customer_name, SUM(oi.qty * oi.base_price) AS buy, SUM(oi.qty) AS pcs
             FROM orders o JOIN order_items oi ON oi.order_id = o.id AND oi.party_id = ?
             WHERE o.order_date BETWEEN ? AND ? AND o.status <> 'refunded' GROUP BY o.id, o.order_date, o.status, o.customer_name ORDER BY o.id"
        );
        $q->execute([$partyId, $dFrom, $dTo]);
        foreach ($q->fetchAll() as $r) {
            if (!isset($seenOrders[(int)$r['id']])) {
                $absent[] = ['order_id' => (int)$r['id'], 'date' => $r['order_date'], 'status' => $r['status'], 'name' => $r['customer_name'], 'buy' => round((float)$r['buy'], 2), 'pcs' => (int)$r['pcs']];
            }
        }
    }
    $billed = $billTotal !== null ? $billTotal : ($entries && array_filter($entries, static fn($e) => $e['amount'] !== null) ? round($t['bill_file'], 2) : null);
    $res = [
        'rows' => $rows, 'distinct' => count($uniq), 'listed' => count($entries), 'matched' => count($seenOrders), 'not_found' => $notFound,
        'billed' => $billed, 'billed_source' => $billTotal !== null ? 'typed' : ($billed !== null ? 'file' : ''),
        'mine_counted' => round($t['mine_counted'], 2), 'mine_all' => round($t['mine_all'], 2), 'refunded' => round($t['refunded'], 2),
        'unset' => round($t['unset'], 2), 'other' => round($t['other'], 2), 'dup_count' => $dupCount, 'dup_amount' => round($dupAmount, 2),
        'absent' => $absent, 'absent_total' => round(array_sum(array_column($absent, 'buy')), 2), 'range' => [$dFrom, $dTo],
        'file_total' => round($t['bill_file'], 2), 'has_amounts' => (bool)array_filter($entries, static fn($e) => $e['amount'] !== null),
    ];
    $res['diff'] = $billed !== null ? round($billed - $res['mine_counted'], 2) : null;
    $res['reasons'] = bc_reasons($res);
    return $res;
}

/** The difference (bill minus panel buying) split into reasons. Each: [key, title, amount, count, text]. The rest is "not explained yet". */
function bc_reasons(array $r): array
{
    $out = [];
    if ($r['diff'] === null) {
        return $out;
    }
    $n = static fn(string $k) => count(array_filter($r['rows'], static fn($x) => $x['kind'] === $k));
    $sum = static fn(string $k) => round(array_sum(array_map(static fn($x) => (float)($x['bill'] ?? 0), array_filter($r['rows'], static fn($x) => $x['kind'] === $k))), 2);
    if ($r['has_amounts']) { // the file has an amount per order: every reason is measured from the dealer's own figures
        if ($n('missing')) {
            $out[] = ['missing', 'IDs that are not in the panel', $sum('missing'), $n('missing'), 'The dealer billed these but no order in the panel has the ID (check the typing, or the order was never entered here).'];
        }
        if ($n('refunded')) {
            $out[] = ['refunded', 'Orders refunded in the panel', $sum('refunded'), $n('refunded'), 'The customer was refunded, so the panel left their buying out. The dealer still billed them.'];
        }
        if ($n('unset')) {
            $out[] = ['unset', 'Pieces with "dealer not set" in the panel', $sum('unset'), $n('unset'), 'The pieces exist in the panel but no dealer is saved on them, so they are not in this dealer\'s buying. Set the dealer and the panel catches up.'];
        }
        if ($n('other')) {
            $out[] = ['other', 'Orders under another dealer in the panel', $sum('other'), $n('other'), 'The panel has these pieces with a different dealer.'];
        }
        if ($n('empty')) {
            $out[] = ['empty', 'Orders with no pieces of this dealer', $sum('empty'), $n('empty'), 'The order exists but the panel has no piece of this dealer in it.'];
        }
        $price = round(array_sum(array_map(static fn($x) => $x['kind'] === 'price' ? (float)$x['delta'] : 0.0, $r['rows'])), 2);
        if ($n('price')) {
            $out[] = ['price', 'Price or quantity is different', $price, $n('price'), 'Same order on both sides, but the amounts do not match (see the table: the panel pieces x buying price against the dealer\'s amount).'];
        }
        if ($r['dup_count'] > 0 && $r['dup_amount'] != 0.0) {
            $out[] = ['dup', 'The same ID listed more than once', $r['dup_amount'], $r['dup_count'], 'The dealer\'s file has the same order on more than one line, so the bill counts it again.'];
        }
        $explained = array_sum(array_column($out, 2));
    } else { // only the bill total is known: what the panel can measure from its own side
        if ($r['refunded'] > 0.004) {
            $out[] = ['refunded', 'Orders refunded in the panel', $r['refunded'], $n('refunded'), 'The panel left these out. If the dealer billed them, the bill is higher by this much.'];
        }
        if ($r['unset'] > 0.004) {
            $out[] = ['unset', 'Pieces with "dealer not set" in the panel', $r['unset'], $n('unset') + count(array_filter($r['rows'], static fn($x) => $x['kind'] !== 'unset' && $x['unset'] > 0.004)), 'These pieces are in the listed orders but have no dealer in the panel, so they are not counted for this dealer.'];
        }
        if ($r['other'] > 0.004) {
            $out[] = ['other', 'Pieces under another dealer in the panel', $r['other'], $n('other'), 'The panel has these pieces with a different dealer. Not counted here.'];
        }
        $explained = array_sum(array_column($out, 2));
    }
    $left = round($r['diff'] - $explained, 2);
    $out[] = ['left', 'Not explained yet', $left, 0, $r['has_amounts'] ? 'Not covered by the points above: round-offs, charges (packing, GST, courier) or items the dealer added. Ask for the line-wise bill.' : 'Price or quantity differences cannot be seen without the dealer\'s amount per order. Upload his bill with one amount per order to see them.'];
    return $out;
}
