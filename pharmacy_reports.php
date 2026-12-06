<?php
require_once 'config.php';
require_role('pharmacy');
$pharmacy = pharmacy_for_user((int)current_user()['id']);
if (!$pharmacy) {
    http_response_code(403);
    exit('Create your pharmacy listing before viewing reports.');
}
$pharmacyId = (int)$pharmacy['id'];
$reportTypes = ['inventory'=>'Inventory','low'=>'Low stock','out'=>'Out of stock','expiry'=>'Expired / expiring','requests'=>'Customer requests','movements'=>'Stock updates'];
$type = input_string($_GET, 'type');
if (!isset($reportTypes[$type])) $type = 'inventory';
$search = input_string($_GET, 'q');
$rows = [];
$headers = [];

if (in_array($type, ['inventory','low','out','expiry'], true)) {
    $query = db()->prepare(
        'SELECT m.id AS medicine_id,m.name AS medicine,m.category,m.minimum_stock_level,
                s.batch_number,s.expiry_date,s.quantity,s.unit_price,s.last_update
         FROM medicines m LEFT JOIN medicine_stock s ON s.medicine_id=m.id AND s.pharmacy_id=m.pharmacy_id
         WHERE m.pharmacy_id=?
         ORDER BY m.name,s.expiry_date,s.batch_number'
    );
    $query->execute([$pharmacyId]);
    $rows = $query->fetchAll();
    $usableByMedicine = [];
    foreach ($rows as $row) {
        if ($row['expiry_date'] === null || $row['expiry_date'] >= date('Y-m-d')) {
            $usableByMedicine[$row['medicine_id']] = ($usableByMedicine[$row['medicine_id']] ?? 0) + (int)$row['quantity'];
        }
    }
    $rows = array_values(array_filter($rows, static function ($row) use ($type,$search,$usableByMedicine) {
        $matchesSearch = $search === '' || stripos($row['medicine'],$search)!==false || stripos((string)$row['category'],$search)!==false || stripos((string)$row['batch_number'],$search)!==false;
        if (!$matchesSearch) return false;
        $usable = ($row['expiry_date'] === null || $row['expiry_date'] >= date('Y-m-d'));
        if ($type === 'expiry') {
            $nearExpiry = $row['expiry_date'] !== null && $row['expiry_date'] >= date('Y-m-d') && $row['expiry_date'] <= date('Y-m-d',strtotime('+30 days'));
            return !$usable || $nearExpiry;
        }
        if (!$usable && $type !== 'inventory') return false;
        $medicineQuantity = $usableByMedicine[$row['medicine_id']] ?? 0;
        if ($type === 'low') return $medicineQuantity > 0 && $medicineQuantity <= (int)$row['minimum_stock_level'];
        if ($type === 'out') return $medicineQuantity === 0;
        return true;
    }));
    $headers = ['Medicine','Category','Batch number','Expiry date','Batch quantity','Unit price','Total usable medicine stock','Minimum stock level','Updated','Status'];
    foreach ($rows as &$row) {
        $row['usable_total'] = $usableByMedicine[$row['medicine_id']] ?? 0;
        $row['status'] = $row['usable_total'] === 0 ? 'Out of Stock' : ($row['usable_total'] <= (int)$row['minimum_stock_level'] ? 'Low Stock' : 'In Stock');
    }
    unset($row);
} elseif ($type === 'requests') {
    $query = db()->prepare(
        'SELECT u.name AS customer,m.medicine_name,m.requested_quantity,m.availability_status,m.available_quantity,m.customer_message,m.status,r.reply_text AS pharmacy_reply,r.quoted_price AS reply_price,r.collection_instructions,m.created_at,r.created_at AS replied_at
         FROM pharmacy_messages m INNER JOIN users u ON u.id=m.customer_id
         LEFT JOIN pharmacy_replies r ON r.message_id=m.id
         WHERE m.pharmacy_id=? ORDER BY m.id DESC,r.id DESC LIMIT 1000'
    );
    $query->execute([$pharmacyId]);
    $rows = array_values(array_filter($query->fetchAll(), static function ($row) use ($search) {
        return $search === '' || stripos($row['customer'],$search)!==false || stripos($row['medicine_name'],$search)!==false || stripos($row['status'],$search)!==false;
    }));
    $headers = ['Customer','Medicine','Requested quantity','Availability at request','Available quantity at request','Customer message','Request status','Pharmacy reply','Quoted price','Collection instructions','Requested at','Replied at'];
} else {
    $query = db()->prepare(
        'SELECT COALESCE(m.name,sm.notes) AS medicine,m.category,s.batch_number,sm.movement_type,sm.quantity_before,sm.quantity_after,sm.quantity_delta,sm.notes,u.name AS changed_by,sm.created_at
         FROM stock_movements sm LEFT JOIN medicines m ON m.id=sm.medicine_id
         LEFT JOIN medicine_stock s ON s.id=sm.stock_id
         INNER JOIN users u ON u.id=sm.changed_by
         WHERE sm.pharmacy_id=? ORDER BY sm.id DESC LIMIT 1000'
    );
    $query->execute([$pharmacyId]);
    $rows = array_values(array_filter($query->fetchAll(), static function ($row) use ($search) {
        return $search === '' || stripos((string)$row['medicine'],$search)!==false || stripos((string)$row['batch_number'],$search)!==false || stripos($row['movement_type'],$search)!==false;
    }));
    $headers = ['Medicine','Category','Batch number','Movement type','Quantity before','Quantity after','Quantity change','Notes','Updated by','Date'];
}

if (input_string($_GET, 'export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="medimap-' . $type . '-report-' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output','w');
    if ($output === false) throw new RuntimeException('Unable to create the report download.');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output,$headers);
    foreach ($rows as $row) {
        $values = [];
        if (in_array($type,['inventory','low','out','expiry'],true)) {
            $values = [$row['medicine'],$row['category'],$row['batch_number'],$row['expiry_date'],$row['quantity'],$row['unit_price'],$row['usable_total'],$row['minimum_stock_level'],$row['last_update'],$row['status']];
        } else {
            $values = array_values($row);
        }
        fputcsv($output,array_map(static function($value) {
            $value=(string)($value??'');
            return preg_match('/^[\s]*[=+\-@]/',$value)?"'".$value:$value;
        },$values));
    }
    fclose($output);
    exit;
}
layout_start('Pharmacy reports');
?>
<div class="pharmacy-shell">
<aside class="pharmacy-sidebar"><div class="sidebar-identity"><span class="brand-mark">✚</span><div><strong><?=e($pharmacy['name'])?></strong><small>Pharmacy administration</small></div></div><nav aria-label="Pharmacy administration">
<a class="sidebar-link" href="pharmacy_dashboard.php">▦ <span>Dashboard</span></a><a class="sidebar-link" href="pharmacy.php">▤ <span>Medicine inventory</span></a><a class="sidebar-link" href="pharmacy_messages.php">✉ <span>Customer messages</span></a><a class="sidebar-link active" href="pharmacy_reports.php">▥ <span>Reports</span></a><a class="sidebar-link" href="index.php">⌖ <span>Customer directory</span></a></nav>
<div class="sidebar-foot"><span class="sidebar-avatar"><?=e(strtoupper(substr(current_user()['name'],0,1)))?></span><span><strong><?=e(current_user()['name'])?></strong><small><?=e($pharmacy['access_role']??'owner')?> account</small></span><a href="logout.php" aria-label="Log out">↗</a></div></aside>
<div class="pharmacy-workspace">
<div class="page-heading"><div><span class="eyebrow">PHARMACY REPORTS</span><h1><?=e($reportTypes[$type])?></h1><p class="muted"><?=count($rows)?> records · inventory includes reported batch data</p></div><div class="inline-actions"><a class="btn btn-light" href="pharmacy_reports.php?type=<?=urlencode($type)?>&q=<?=urlencode($search)?>&export=csv">Export CSV</a><button type="button" class="btn" onclick="window.print()">Print report</button></div></div>
<nav class="report-tabs" aria-label="Report type"><?php foreach($reportTypes as $key=>$label): ?><a class="<?=$type===$key?'active':''?>" href="pharmacy_reports.php?type=<?=urlencode($key)?>"><?=e($label)?></a><?php endforeach; ?></nav>
<form method="get" class="dashboard-search report-search"><input type="hidden" name="type" value="<?=e($type)?>"><label class="sr-only" for="report-search">Filter report</label><input id="report-search" name="q" value="<?=e($search)?>" placeholder="Filter this report"><button class="small-button">Filter</button></form>
<section class="dashboard-panel table-panel"><div class="table-scroll"><table><thead><tr><?php foreach($headers as $header): ?><th><?=e($header)?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach($rows as $row): ?><tr>
<?php if(in_array($type,['inventory','low','out','expiry'],true)): ?><td><?=e($row['medicine'])?></td><td><?=e($row['category']??'—')?></td><td><?=e($row['batch_number'])?></td><td><?=e($row['expiry_date']??'Not set')?></td><td><?=(int)$row['quantity']?></td><td>₹<?=number_format((float)$row['unit_price'],2)?></td><td><?=(int)$row['usable_total']?></td><td><?=(int)$row['minimum_stock_level']?></td><td><?=e($row['last_update'])?></td><td><span class="status-pill stock-<?=e(stock_status_class($row['status']))?>"><?=e($row['status'])?></span></td>
<?php else: foreach($row as $value): ?><td><?=e((string)($value??'—'))?></td><?php endforeach; endif; ?>
</tr><?php endforeach; ?>
<?php if(!$rows): ?><tr><td colspan="<?=count($headers)?>" class="muted">No records match this report.</td></tr><?php endif; ?>
</tbody></table></div></section>
<p class="small muted">Expiry reports include already-expired batches and batches expiring in the next 30 days. Customer requests do not reserve stock.</p>
</div></div>
<?php layout_end(); ?>
