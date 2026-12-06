<?php
require_once 'config.php';
$q = trim($_GET['q'] ?? '');
$city = trim($_GET['city'] ?? '');
$sql = "SELECT p.* FROM pharmacies p WHERE p.is_approved=1";
$params = [];
if ($city !== '') { $sql .= " AND (p.city LIKE ? OR p.address LIKE ?)"; $params[] = "%$city%"; $params[] = "%$city%"; }
if ($q !== '') {
    $sql .= " AND (p.name LIKE ? OR p.city LIKE ? OR p.address LIKE ? OR EXISTS
             (SELECT 1 FROM medicines mx WHERE mx.pharmacy_id=p.id AND mx.name LIKE ?))";
    foreach (range(1,4) as $_) $params[] = "%$q%";
}
$sql .= " ORDER BY p.name";
$stmt = db()->prepare($sql); $stmt->execute($params); $pharmacies = $stmt->fetchAll();
$medicinesByPharmacy = [];
if ($pharmacies) {
    $pharmacyIds = array_column($pharmacies, 'id');
    $placeholders = implode(',', array_fill(0, count($pharmacyIds), '?'));
    $medicineQuery = db()->prepare(
        "SELECT m.id,m.pharmacy_id,m.name,m.description,m.price,m.minimum_stock_level,m.in_stock,
                COALESCE(s.batch_count,0) AS batch_count,
                COALESCE(s.usable_quantity,0) AS usable_quantity,
                COALESCE(s.expired_batch_count,0) AS expired_batch_count,
                s.last_stock_update,s.min_stock_price,s.max_stock_price
         FROM medicines m LEFT JOIN (
             SELECT medicine_id,pharmacy_id,COUNT(*) AS batch_count,
                    SUM(CASE WHEN expiry_date IS NULL OR expiry_date>=CURDATE() THEN quantity ELSE 0 END) AS usable_quantity,
                    SUM(CASE WHEN expiry_date<CURDATE() THEN 1 ELSE 0 END) AS expired_batch_count,
                    MAX(last_update) AS last_stock_update,
                    MIN(CASE WHEN expiry_date IS NULL OR expiry_date>=CURDATE() THEN unit_price END) AS min_stock_price,
                    MAX(CASE WHEN expiry_date IS NULL OR expiry_date>=CURDATE() THEN unit_price END) AS max_stock_price
             FROM medicine_stock WHERE pharmacy_id IN ($placeholders) GROUP BY medicine_id,pharmacy_id
         ) s ON s.medicine_id=m.id AND s.pharmacy_id=m.pharmacy_id
         WHERE m.pharmacy_id IN ($placeholders)
         ORDER BY m.name"
    );
    $medicineQuery->execute(array_merge($pharmacyIds, $pharmacyIds));
    foreach ($medicineQuery->fetchAll() as $medicine) $medicinesByPharmacy[$medicine['pharmacy_id']][] = $medicine;
}
layout_start('Find nearby pharmacies');
?>
<section class="hero">
  <div class="hero-copy">
    <span class="eyebrow">YOUR LOCAL HEALTH DIRECTORY</span>
    <h1>Medicine nearby.<br><span>Care made easier.</span></h1>
    <p>Search pharmacies and see their reported medicine stock before you call or travel.</p>
    <form class="search-form" method="get">
      <label class="sr-only" for="q">Medicine or pharmacy</label>
      <input id="q" name="q" value="<?=e($q)?>" placeholder="Medicine or pharmacy name">
      <input name="city" value="<?=e($city)?>" placeholder="City / area">
      <button class="btn" type="submit">Search</button>
    </form>
    <button class="btn btn-light" type="button" id="locate-me" title="Clears medicine and city filters to find all nearby pharmacies">⌖ Find pharmacies near my location</button>
    <p id="location-status" class="small muted" role="status" aria-live="polite">Allow location access when your browser asks. Location is used in this page only.</p>
  </div>
  <div class="hero-art"><div class="cross">✚</div><div class="art-pill">Nearby care</div><div class="art-circle"></div></div>
</section>
<section class="section-head">
  <div><span class="eyebrow">DIRECTORY</span><h2><?= $q !== '' ? 'Search results' : 'Pharmacies to explore' ?></h2></div>
  <span class="result-count"><?=count($pharmacies)?> listings</span>
</section>
<div class="content-grid">
  <section class="pharmacy-list">
  <?php if (!$pharmacies): ?>
    <div class="empty-state"><div class="empty-icon">⌕</div><h3>No pharmacies found</h3><p>Try another medicine name or city. Pharmacy listings depend on the data entered by administrators.</p></div>
  <?php endif; ?>
  <?php foreach ($pharmacies as $p): ?>
    <article class="pharmacy-card" data-lat="<?=e((string)$p['latitude'])?>" data-lng="<?=e((string)$p['longitude'])?>" data-name="<?=e($p['name'])?>">
      <div class="pharmacy-icon">✚</div><div class="pharmacy-info">
        <div class="card-title-row"><h3><?=e($p['name'])?></h3><span class="status-pill">Listed</span></div>
        <p class="muted"><?=e($p['address'])?>, <?=e($p['city'])?></p>
        <p class="detail-line">☎ <?=e($p['phone'])?> <span>·</span> ◷ <?=e($p['opening_hours'])?></p>
        <?php $listedMedicines=$medicinesByPharmacy[$p['id']]??[]; ?>
        <?php if ($listedMedicines): ?><div class="customer-stock"><strong>Medicine stock reported by pharmacy</strong>
          <?php foreach($listedMedicines as $medicine):
            $batchCount=(int)$medicine['batch_count']; $usable=(int)($medicine['usable_quantity']??0);
            if ($batchCount > 0) {
                $stockStatus = $usable > 0 ? stock_status_for($usable,(int)$medicine['minimum_stock_level']) : ((int)$medicine['expired_batch_count']===$batchCount ? 'Expired' : 'Out of Stock');
                $stockClass = stock_status_class($stockStatus);
                $stockText = $stockStatus . ' · ' . $usable . ' usable';
            } elseif (!(int)$medicine['in_stock']) {
                $stockStatus = 'Unavailable'; $stockClass = 'danger'; $stockText = $stockStatus;
            } else {
                $stockStatus = 'Not reported'; $stockClass = 'default'; $stockText = 'Stock not reported';
            }
            $minPrice=$medicine['min_stock_price']; $maxPrice=$medicine['max_stock_price'];
          ?>
          <div class="customer-stock-row"><div><strong><?=e($medicine['name'])?></strong>
            <?php if($medicine['description']): ?><span class="muted small"><?=e($medicine['description'])?></span><?php endif; ?>
            <?php if($batchCount>0 && $minPrice!==null): ?><span class="muted small"><?=((float)$minPrice===(float)$maxPrice?'₹'.number_format((float)$minPrice,2):'₹'.number_format((float)$minPrice,2).'–₹'.number_format((float)$maxPrice,2))?></span>
            <?php elseif($medicine['price']!==null): ?><span class="muted small">₹<?=number_format((float)$medicine['price'],2)?></span><?php endif; ?>
            <span class="stock-report small"><?php if($medicine['last_stock_update']): ?><?=e(stock_status_label($stockStatus))?>: <?=e(date('d M Y, g:i A',strtotime($medicine['last_stock_update'])))?><?php elseif($stockStatus==='Not reported'): ?>Availability has not been reported<?php endif; ?></span>
          </div><span class="status-pill stock-<?=e($stockClass)?>"><?=e($stockText)?></span></div>
          <?php endforeach; ?>
        </div><?php else: ?><p class="medicine-tags">No medicine listings are available.</p><?php endif; ?>
        <?php if ($p['description']): ?><p><?=e($p['description'])?></p><?php endif; ?>
        <div class="card-actions"><a class="btn confirm-stock" href="messages.php?pharmacy=<?=(int)$p['id']?>">Message pharmacy</a><a class="text-button" href="tel:<?=e(preg_replace('/[^0-9+]/','',$p['phone']))?>">Call to confirm</a><button class="text-button show-on-map" type="button">Show on map ↗</button><a class="text-button" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query=<?=urlencode($p['name'].' '.$p['address'].' '.$p['city'])?>">Get directions ↗</a><span class="distance" aria-live="polite"></span></div>
      </div>
    </article>
  <?php endforeach; ?>
  </section>
  <aside class="map-panel"><div class="map-heading"><div><h3>Pharmacy map</h3><p class="muted small">Select a listing to view its location</p></div><span class="map-pin">⌖</span></div><div id="map" aria-label="Map of pharmacies"></div><p class="map-note">Map tiles require an internet connection. Confirm a pharmacy's stock and hours by phone before travelling.</p></aside>
</div>
<script>
window.MEDIMAP_POINTS = <?=json_encode(array_map(function($p){return ['id'=>(int)$p['id'],'name'=>$p['name'],'lat'=>$p['latitude'] === null ? null : (float)$p['latitude'],'lng'=>$p['longitude'] === null ? null : (float)$p['longitude'],'address'=>$p['address'].', '.$p['city']];}, $pharmacies), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
</script>
<?php layout_end(); ?>
