<?php
require_once 'config.php';
require_role('pharmacy');
$userId = (int)current_user()['id'];
$pharmacy = pharmacy_for_user($userId);
if (!$pharmacy) {
    header('Location: pharmacy.php');
    exit;
}
$pharmacyId = (int)$pharmacy['id'];
$search = input_string($_GET, 'q');
$inventoryQuery = db()->prepare(
    'SELECT m.id,m.name,m.category,m.minimum_stock_level,
            COALESCE(s.usable_quantity,0) AS usable_quantity,
            COALESCE(s.expired_quantity,0) AS expired_quantity,
            s.nearest_expiry
     FROM medicines m LEFT JOIN (
         SELECT medicine_id,
                SUM(CASE WHEN expiry_date IS NULL OR expiry_date>=CURDATE() THEN quantity ELSE 0 END) AS usable_quantity,
                SUM(CASE WHEN expiry_date<CURDATE() THEN quantity ELSE 0 END) AS expired_quantity,
                MIN(CASE WHEN expiry_date>=CURDATE() AND quantity>0 THEN expiry_date END) AS nearest_expiry
         FROM medicine_stock WHERE pharmacy_id=? GROUP BY medicine_id
     ) s ON s.medicine_id=m.id
     WHERE m.pharmacy_id=? ORDER BY m.name'
);
$inventoryQuery->execute([$pharmacyId,$pharmacyId]);
$allInventory = $inventoryQuery->fetchAll();
$inventory = array_values(array_filter($allInventory, static function ($item) use ($search) {
    if ($search === '') return true;
    return stripos($item['name'], $search) !== false ||
        stripos((string)$item['category'], $search) !== false;
}));
$stats = ['medicines'=>count($allInventory),'available'=>0,'low'=>0,'out'=>0,'expired'=>0,'expiring'=>0];
foreach ($allInventory as $item) {
    $quantity = (int)$item['usable_quantity'];
    $minimum = (int)$item['minimum_stock_level'];
    $stats['available'] += $quantity;
    if ($quantity === 0) $stats['out']++;
    elseif ($quantity <= $minimum) $stats['low']++;
    if ((int)$item['expired_quantity'] > 0) $stats['expired']++;
    if ($item['nearest_expiry'] && $item['nearest_expiry'] <= (new DateTimeImmutable('+30 days'))->format('Y-m-d')) $stats['expiring']++;
}
$pendingQuery = db()->prepare("SELECT COUNT(*) FROM pharmacy_messages WHERE pharmacy_id=? AND status='awaiting_pharmacy'");
$pendingQuery->execute([$pharmacyId]);
$stats['pending'] = (int)$pendingQuery->fetchColumn();
$recentMessagesQuery = db()->prepare(
    'SELECT m.id,m.medicine_name,m.requested_quantity,m.availability_status,m.status,m.created_at,u.name AS customer_name
     FROM pharmacy_messages m INNER JOIN users u ON u.id=m.customer_id
     WHERE m.pharmacy_id=? ORDER BY m.id DESC LIMIT 6'
);
$recentMessagesQuery->execute([$pharmacyId]);
$recentMessages = $recentMessagesQuery->fetchAll();
$recentMovementsQuery = db()->prepare(
    'SELECT sm.movement_type,sm.quantity_delta,sm.created_at,sm.notes,COALESCE(m.name,sm.notes) AS medicine_name
     FROM stock_movements sm LEFT JOIN medicines m ON m.id=sm.medicine_id
     WHERE sm.pharmacy_id=? ORDER BY sm.id DESC LIMIT 6'
);
$recentMovementsQuery->execute([$pharmacyId]);
$recentMovements = $recentMovementsQuery->fetchAll();
$expiryQuery = db()->prepare(
    'SELECT m.name AS medicine,s.batch_number,s.expiry_date,s.quantity
     FROM medicine_stock s INNER JOIN medicines m ON m.id=s.medicine_id
     WHERE s.pharmacy_id=? AND m.pharmacy_id=? AND s.quantity>0 AND s.expiry_date IS NOT NULL
       AND s.expiry_date<=DATE_ADD(CURDATE(),INTERVAL 30 DAY)
     ORDER BY s.expiry_date LIMIT 10'
);
$expiryQuery->execute([$pharmacyId,$pharmacyId]);
$expiryBatches = $expiryQuery->fetchAll();
layout_start('Pharmacy dashboard');
?>
<div class="pharmacy-shell">
<aside class="pharmacy-sidebar">
  <div class="sidebar-identity"><span class="brand-mark">✚</span><div><strong><?=e($pharmacy['name'])?></strong><small>Pharmacy administration</small></div></div>
  <nav aria-label="Pharmacy administration">
    <a class="sidebar-link active" href="pharmacy_dashboard.php">▦ <span>Dashboard</span></a>
    <a class="sidebar-link" href="pharmacy.php">▤ <span>Medicine inventory</span></a>
    <a class="sidebar-link" href="pharmacy_messages.php">✉ <span>Customer messages</span><span class="sidebar-count"><?=$stats['pending']?></span></a>
    <a class="sidebar-link" href="pharmacy_reports.php">▥ <span>Reports</span></a>
    <a class="sidebar-link" href="index.php">⌖ <span>Customer directory</span></a>
  </nav>
  <div class="sidebar-foot"><span class="sidebar-avatar"><?=e(strtoupper(substr(current_user()['name'],0,1)))?></span><span><strong><?=e(current_user()['name'])?></strong><small><?=e($pharmacy['access_role']??'owner')?> account</small></span><a href="logout.php" aria-label="Log out">↗</a></div>
</aside>
<div class="pharmacy-workspace">
  <div class="dashboard-toolbar">
    <div><span class="eyebrow">OVERVIEW</span><h1>Pharmacy dashboard</h1></div>
    <form method="get" class="dashboard-search"><label class="sr-only" for="dashboard-search">Search medicines</label><input id="dashboard-search" name="q" value="<?=e($search)?>" placeholder="Search medicines or categories"><button class="small-button">Search</button></form>
    <a class="notification-link" href="pharmacy_messages.php" aria-label="<?=$stats['pending']?> pending messages">♧<?php if($stats['pending']): ?><span><?=$stats['pending']?></span><?php endif; ?></a>
  </div>
  <?php if(!(int)$pharmacy['is_approved']): ?><div class="notice">This pharmacy profile is awaiting approval. Customer requests become available after approval.</div><?php endif; ?>
  <div class="dashboard-stats">
    <article class="dashboard-stat"><span class="metric-icon green">▤</span><span>Total medicines</span><strong><?=$stats['medicines']?></strong><small>Active listings</small></article>
    <article class="dashboard-stat"><span class="metric-icon blue">▥</span><span>Available units</span><strong><?=number_format($stats['available'])?></strong><small>Unexpired batch stock</small></article>
    <article class="dashboard-stat"><span class="metric-icon amber">!</span><span>Low-stock medicines</span><strong><?=$stats['low']?></strong><small>At or below minimum level</small></article>
    <article class="dashboard-stat"><span class="metric-icon red">×</span><span>Out of stock</span><strong><?=$stats['out']?></strong><small>No usable stock reported</small></article>
    <article class="dashboard-stat"><span class="metric-icon violet">✉</span><span>Pending requests</span><strong><?=$stats['pending']?></strong><small>Waiting for a pharmacy reply</small></article>
    <article class="dashboard-stat"><span class="metric-icon red">◷</span><span>Expiry watch</span><strong><?=$stats['expired']?></strong><small><?=$stats['expiring']?> medicine<?=($stats['expiring']===1?'':'s')?> expiring in 30 days</small></article>
  </div>
  <section class="dashboard-panel">
    <div class="dashboard-panel-head"><div><span class="eyebrow">INVENTORY</span><h2><?= $search !== '' ? 'Matching medicines' : 'Medicine stock overview' ?></h2></div><a class="btn" href="pharmacy.php">Manage inventory</a></div>
    <?php if(!$inventory): ?><p class="muted"><?= $search !== '' ? 'No medicine matched that search.' : 'No medicines are listed yet.' ?></p><?php else: ?>
    <div class="table-scroll"><table><thead><tr><th>Medicine</th><th>Category</th><th>Usable stock</th><th>Minimum</th><th>Status</th><th>Expiry</th></tr></thead><tbody>
      <?php foreach($inventory as $item): $qty=(int)$item['usable_quantity'];$minimum=(int)$item['minimum_stock_level'];$status=$qty===0?'Out of Stock':($qty<=$minimum?'Low Stock':'In Stock'); ?>
      <tr><td><strong><?=e($item['name'])?></strong><?php if((int)$item['expired_quantity']>0): ?><br><span class="small stock-expiry-note"><?=(int)$item['expired_quantity']?> expired units excluded</span><?php endif; ?></td><td><?=e($item['category']??'—')?></td><td><?=number_format($qty)?></td><td><?=$minimum?></td><td><span class="status-pill stock-<?=e(stock_status_class($status))?>"><?=e($status)?></span></td><td><?=$item['nearest_expiry']?e(date('d M Y',strtotime($item['nearest_expiry']))):'—'?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>
  <div class="dashboard-columns">
    <section class="dashboard-panel"><div class="dashboard-panel-head"><div><span class="eyebrow">CUSTOMER CARE</span><h2>Recent customer requests</h2></div><a class="text-button" href="pharmacy_messages.php">View inbox →</a></div>
      <?php if(!$recentMessages): ?><p class="muted">No customer requests yet.</p><?php else: ?><div class="recent-activity"><?php foreach($recentMessages as $message): ?><a href="pharmacy_messages.php#request-<?=(int)$message['id']?>" class="activity-row"><span class="activity-dot"></span><span><strong><?=e($message['customer_name'])?> · <?=e($message['medicine_name'])?></strong><small><?=(int)$message['requested_quantity']?> requested · <?=e(request_availability_label($message['availability_status']))?> · <?=e(date('d M, g:i A',strtotime($message['created_at'])))?></small></span><span class="status-pill"><?=e($message['status']==='awaiting_pharmacy'?'Pending':($message['status']==='replied'?'Replied':'Dispensed'))?></span></a><?php endforeach; ?></div><?php endif; ?>
    </section>
    <section class="dashboard-panel"><div class="dashboard-panel-head"><div><span class="eyebrow">INVENTORY ACTIVITY</span><h2>Recent stock updates</h2></div><a class="text-button" href="pharmacy_reports.php?type=movements">View report →</a></div>
      <?php if(!$recentMovements): ?><p class="muted">Stock changes will appear here.</p><?php else: ?><div class="recent-activity"><?php foreach($recentMovements as $movement): ?><div class="activity-row"><span class="activity-dot stock-<?=((int)$movement['quantity_delta']<0?'danger':'good')?>"></span><span><strong><?=e($movement['medicine_name'])?> · <?=e(ucfirst($movement['movement_type']))?></strong><small><?=((int)$movement['quantity_delta']>0?'+':'')?><?=(int)$movement['quantity_delta']?> units · <?=e(date('d M, g:i A',strtotime($movement['created_at'])))?></small></span></div><?php endforeach; ?></div><?php endif; ?>
    </section>
  </div>
  <section class="dashboard-panel expiry-panel"><div class="dashboard-panel-head"><div><span class="eyebrow">EXPIRY MONITOR</span><h2>Expired and expiring batches</h2></div><a class="text-button" href="pharmacy_reports.php?type=expiry">View expiry report →</a></div>
    <?php if(!$expiryBatches): ?><p class="muted">No expired or near-expiry stock batches.</p><?php else: ?><div class="table-scroll"><table><thead><tr><th>Medicine</th><th>Batch</th><th>Expiry date</th><th>Quantity</th><th>Alert</th></tr></thead><tbody>
      <?php foreach($expiryBatches as $batch): $expired=$batch['expiry_date']<date('Y-m-d'); ?><tr><td><?=e($batch['medicine'])?></td><td><?=e($batch['batch_number'])?></td><td><?=e(date('d M Y',strtotime($batch['expiry_date'])))?></td><td><?=(int)$batch['quantity']?></td><td><span class="status-pill <?=$expired?'stock-danger':'stock-warning'?>"><?=$expired?'Expired':'Expiring soon'?></span></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </section>
  <div class="dashboard-footnote">Inventory and availability are pharmacy-reported. Requests do not reserve stock; only confirmed dispensing updates quantities.</div>
</div>
</div>
<?php layout_end(); ?>
