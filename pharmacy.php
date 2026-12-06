<?php
require_once 'config.php';
require_role('pharmacy'); verify_csrf();
$uid = (int)current_user()['id'];
$pharmacy = pharmacy_for_user($uid);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save_pharmacy') {
            $name=input_string($_POST,'name'); $address=input_string($_POST,'address'); $city=input_string($_POST,'city'); $phone=input_string($_POST,'phone');
            $email=input_string($_POST,'email'); $hours=input_string($_POST,'opening_hours'); $description=input_string($_POST,'description');
            $lat=input_string($_POST,'latitude'); $lng=input_string($_POST,'longitude');
            if (!$name || !$address || !$city || !$phone) throw new RuntimeException('Name, address, city, and phone are required.');
            if ($pharmacy) {
                if (($pharmacy['access_role'] ?? '') !== 'owner') throw new RuntimeException('Only the pharmacy owner can change pharmacy details.');
                $st=db()->prepare('UPDATE pharmacies SET name=?,address=?,city=?,phone=?,email=?,opening_hours=?,description=?,latitude=?,longitude=? WHERE id=? AND owner_id=?');
                $st->execute([$name,$address,$city,$phone,$email?:null,$hours?:'Contact pharmacy',$description?:null,$lat!==''?$lat:null,$lng!==''?$lng:null,$pharmacy['id'],$uid]);
                $pharmacyId = (int)$pharmacy['id'];
            } else {
                $st=db()->prepare('INSERT INTO pharmacies(owner_id,name,address,city,phone,email,opening_hours,description,latitude,longitude,is_approved) VALUES(?,?,?,?,?,?,?,?,?,?,0)');
                $st->execute([$uid,$name,$address,$city,$phone,$email?:null,$hours?:'Contact pharmacy',$description?:null,$lat!==''?$lat:null,$lng!==''?$lng:null]);
                $pharmacyId = (int)db()->lastInsertId();
            }
            $adminLink = db()->prepare("INSERT IGNORE INTO pharmacy_admins(pharmacy_id,user_id,access_role) VALUES(?,?,'owner')");
            $adminLink->execute([$pharmacyId,$uid]);
            flash($pharmacy && (int)$pharmacy['is_approved'] === 1
                ? 'Pharmacy details saved.'
                : 'Pharmacy details saved and submitted for admin approval.');
            header('Location: pharmacy.php'); exit;
        }
        if ($action === 'add_medicine') {
            if (!$pharmacy) throw new RuntimeException('Save your pharmacy details first.');
            $name=input_string($_POST,'medicine_name'); $category=input_string($_POST,'category'); $desc=input_string($_POST,'medicine_description'); $price=input_string($_POST,'price');
            $minimumStock = filter_var($_POST['minimum_stock_level'] ?? null, FILTER_VALIDATE_INT);
            if (!$name) throw new RuntimeException('Medicine name is required.');
            if (strlen($name)>150 || strlen($category)>100 || strlen($desc)>255 || $minimumStock===false || $minimumStock<0 || ($price!=='' && !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/',$price))) throw new RuntimeException('Check medicine name, category, minimum stock level, and non-negative price.');
            $st=db()->prepare('INSERT INTO medicines(pharmacy_id,name,category,description,price,minimum_stock_level,in_stock) VALUES(?,?,?,?,?,?,?)');
            $st->execute([$pharmacy['id'],$name,$category?:null,$desc?:null,$price!==''?$price:null,$minimumStock,isset($_POST['in_stock'])?1:0]);
            flash('Medicine listing added.'); header('Location: pharmacy.php'); exit;
        }
        if ($action === 'update_medicine') {
            if (!$pharmacy) throw new RuntimeException('Save your pharmacy details first.');
            $medicineId = filter_var($_POST['medicine_id'] ?? null, FILTER_VALIDATE_INT);
            $name = input_string($_POST, 'medicine_name');
            $category = input_string($_POST, 'category');
            $description = input_string($_POST, 'medicine_description');
            $price = input_string($_POST, 'price');
            $minimumStock = filter_var($_POST['minimum_stock_level'] ?? null, FILTER_VALIDATE_INT);
            if (!$medicineId || $name === '' || strlen($name) > 150 || strlen($category) > 100 || strlen($description) > 255 || $minimumStock===false || $minimumStock<0) throw new RuntimeException('Enter medicine details and a valid non-negative minimum stock level.');
            if ($price !== '' && !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $price)) throw new RuntimeException('Enter a valid non-negative listing price.');
            $update = db()->prepare('UPDATE medicines SET name=?,category=?,description=?,price=?,minimum_stock_level=? WHERE id=? AND pharmacy_id=?');
            $update->execute([$name, $category === '' ? null : $category, $description === '' ? null : $description, $price === '' ? null : $price, $minimumStock, $medicineId, $pharmacy['id']]);
            if (!$update->rowCount()) {
                $check = db()->prepare('SELECT id FROM medicines WHERE id=? AND pharmacy_id=?');
                $check->execute([$medicineId, $pharmacy['id']]);
                if (!$check->fetch()) throw new RuntimeException('Medicine listing not found.');
            }
            $refreshStatuses = db()->prepare(
                "UPDATE medicine_stock SET status=CASE
                    WHEN expiry_date IS NOT NULL AND expiry_date<CURDATE() THEN 'Expired'
                    WHEN quantity=0 THEN 'Out of Stock'
                    WHEN quantity<=? THEN 'Low Stock'
                    ELSE 'In Stock' END
                 WHERE medicine_id=? AND pharmacy_id=?"
            );
            $refreshStatuses->execute([$minimumStock,$medicineId,$pharmacy['id']]);
            flash('Medicine details and low-stock threshold updated. Batch prices remain unchanged.');
            header('Location: pharmacy.php'); exit;
        }
        if ($action === 'save_stock') {
            if (!$pharmacy) throw new RuntimeException('Save your pharmacy details first.');
            $medicineId = filter_var($_POST['medicine_id'] ?? null, FILTER_VALIDATE_INT);
            $stockId = input_string($_POST, 'stock_id');
            $batch = input_string($_POST, 'batch_number');
            $expiry = input_string($_POST, 'expiry_date');
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
            $price = input_string($_POST, 'unit_price');
            if (!$medicineId || $batch === '' || strlen($batch) > 100) throw new RuntimeException('Choose a medicine and enter a batch number (up to 100 characters).');
            if ($quantity === false || $quantity < 0 || $quantity > 2147483647) throw new RuntimeException('Quantity must be a whole number of zero or more.');
            if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $price)) throw new RuntimeException('Enter a valid non-negative price with up to two decimal places.');
            if ($expiry !== '') {
                $expiryDate = DateTimeImmutable::createFromFormat('!Y-m-d', $expiry);
                if (!$expiryDate || $expiryDate->format('Y-m-d') !== $expiry) throw new RuntimeException('Enter a valid expiry date.');
            } else {
                $expiry = null;
            }
            $medicineCheck = db()->prepare('SELECT id,minimum_stock_level FROM medicines WHERE id=? AND pharmacy_id=?');
            $medicineCheck->execute([$medicineId, $pharmacy['id']]);
            $medicineDetails = $medicineCheck->fetch();
            if (!$medicineDetails) throw new RuntimeException('That medicine does not belong to your pharmacy.');
            $minimumStockLevel = (int)$medicineDetails['minimum_stock_level'];

            $pdo = db();
            $pdo->beginTransaction();
            try {
                if ($stockId !== '') {
                    $existingQuery = $pdo->prepare('SELECT * FROM medicine_stock WHERE id=? AND medicine_id=? AND pharmacy_id=? FOR UPDATE');
                    $existingQuery->execute([(int)$stockId, $medicineId, $pharmacy['id']]);
                    $existing = $existingQuery->fetch();
                    if (!$existing) throw new RuntimeException('Stock batch not found.');
                    $status = stock_status_for((int)$quantity, $minimumStockLevel, $expiry);
                    $update = $pdo->prepare('UPDATE medicine_stock SET batch_number=?,expiry_date=?,quantity=?,unit_price=?,status=? WHERE id=? AND pharmacy_id=?');
                    $update->execute([$batch, $expiry, $quantity, $price, $status, $existing['id'], $pharmacy['id']]);
                    $history = $pdo->prepare('INSERT INTO medicine_stock_history(stock_id,medicine_id,pharmacy_id,changed_by,previous_quantity,new_quantity,delta_quantity,previous_price,new_price) VALUES(?,?,?,?,?,?,?,?,?)');
                    $history->execute([$existing['id'], $medicineId, $pharmacy['id'], $uid, $existing['quantity'], $quantity, $quantity - (int)$existing['quantity'], $existing['unit_price'], $price]);
                    $movement = $pdo->prepare('INSERT INTO stock_movements(pharmacy_id,medicine_id,stock_id,changed_by,movement_type,quantity_before,quantity_after,quantity_delta,notes) VALUES(?,?,?,?,?,?,?,?,?)');
                    $movement->execute([$pharmacy['id'], $medicineId, $existing['id'], $uid, 'adjustment', $existing['quantity'], $quantity, $quantity - (int)$existing['quantity'], 'Batch inventory adjusted']);
                } else {
                    $status = stock_status_for((int)$quantity, $minimumStockLevel, $expiry);
                    $insert = $pdo->prepare('INSERT INTO medicine_stock(medicine_id,pharmacy_id,batch_number,expiry_date,quantity,unit_price,status,created_by) VALUES(?,?,?,?,?,?,?,?)');
                    $insert->execute([$medicineId, $pharmacy['id'], $batch, $expiry, $quantity, $price, $status, $uid]);
                    $stockId = (int)$pdo->lastInsertId();
                    $history = $pdo->prepare('INSERT INTO medicine_stock_history(stock_id,medicine_id,pharmacy_id,changed_by,previous_quantity,new_quantity,delta_quantity,new_price) VALUES(?,?,?,?,?,?,?,?)');
                    $history->execute([$stockId, $medicineId, $pharmacy['id'], $uid, 0, $quantity, $quantity, $price]);
                    $movement = $pdo->prepare('INSERT INTO stock_movements(pharmacy_id,medicine_id,stock_id,changed_by,movement_type,quantity_before,quantity_after,quantity_delta,notes) VALUES(?,?,?,?,?,?,?,?,?)');
                    $movement->execute([$pharmacy['id'], $medicineId, $stockId, $uid, 'opening', 0, $quantity, $quantity, 'New batch added']);
                }
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $ex;
            }
            flash('Medicine batch stock saved.');
            header('Location: pharmacy.php'); exit;
        }
        if ($action === 'delete_medicine') {
            if ($pharmacy) {
                $medicineId = filter_var($_POST['medicine_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$medicineId || $medicineId < 1) throw new RuntimeException('Choose a valid medicine listing.');
                $pdo = db();
                $pdo->beginTransaction();
                try {
                    $medicineQuery = $pdo->prepare('SELECT name FROM medicines WHERE id=? AND pharmacy_id=? FOR UPDATE');
                    $medicineQuery->execute([$medicineId,$pharmacy['id']]);
                    $medicine = $medicineQuery->fetch();
                    if (!$medicine) throw new RuntimeException('Medicine listing not found.');
                    $batchesQuery = $pdo->prepare('SELECT id,quantity FROM medicine_stock WHERE medicine_id=? AND pharmacy_id=? FOR UPDATE');
                    $batchesQuery->execute([$medicineId,$pharmacy['id']]);
                    $movement = $pdo->prepare('INSERT INTO stock_movements(pharmacy_id,medicine_id,stock_id,changed_by,movement_type,quantity_before,quantity_after,quantity_delta,notes) VALUES(?,?,?,?,?,?,?,?,?)');
                    foreach ($batchesQuery->fetchAll() as $batch) {
                        $movement->execute([$pharmacy['id'],$medicineId,$batch['id'],$uid,'deleted',$batch['quantity'],0,-(int)$batch['quantity'],'Deleted medicine listing: '.$medicine['name']]);
                    }
                    $delete = $pdo->prepare('DELETE FROM medicines WHERE id=? AND pharmacy_id=?');
                    $delete->execute([$medicineId,$pharmacy['id']]);
                    $pdo->commit();
                } catch (Throwable $ex) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $ex;
                }
            }
            flash('Medicine listing deleted.'); header('Location: pharmacy.php'); exit;
        }
    } catch (Throwable $ex) {
        if ($ex instanceof RuntimeException) $error = $ex->getMessage();
        elseif ($ex instanceof PDOException && (int)($ex->errorInfo[1] ?? 0) === 1062) $error = 'That batch number is already in use for this medicine. Check the batch details and try again.';
        else {
            error_log('Unable to update pharmacy details or stock: ' . $ex->getMessage());
            $error = 'Unable to save changes. Check your entries and database.';
        }
    }
}
$pharmacy = pharmacy_for_user($uid);
$medicines=[]; if($pharmacy){$s=db()->prepare('SELECT * FROM medicines WHERE pharmacy_id=? ORDER BY name');$s->execute([$pharmacy['id']]);$medicines=$s->fetchAll();}
$batchesByMedicine = [];
if ($pharmacy) {
    $s = db()->prepare('SELECT * FROM medicine_stock WHERE pharmacy_id=? ORDER BY medicine_id, expiry_date, batch_number');
    $s->execute([$pharmacy['id']]);
    foreach ($s->fetchAll() as $batch) $batchesByMedicine[$batch['medicine_id']][] = $batch;
}
layout_start('Pharmacy panel');
?>
<div class="page-heading"><div><span class="eyebrow">PHARMACY PORTAL</span><h1>Manage your listing</h1><p class="muted">Keep your contact details and medicine availability up to date.</p></div></div>
<?php if($pharmacy): ?><p class="inline-actions"><a class="btn btn-light" href="pharmacy_dashboard.php">Dashboard</a><a class="btn btn-light" href="pharmacy_messages.php">Open customer messages</a><a class="btn btn-light" href="pharmacy_reports.php">Reports</a></p><?php endif; ?>
<?php if($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<?php if($pharmacy && !(int)$pharmacy['is_approved']): ?><div class="notice">Your pharmacy listing is awaiting admin approval and is not visible in search results yet.</div><?php endif; ?>
<div class="two-col">
<?php if(!$pharmacy || ($pharmacy['access_role']??'owner')==='owner'): ?>
<section class="panel"><h2>Pharmacy details</h2><form method="post" class="stack-form">
<input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save_pharmacy">
<label>Pharmacy name<input name="name" required value="<?=e($pharmacy['name']??'')?>"></label>
<label>Street address<input name="address" required value="<?=e($pharmacy['address']??'')?>"></label>
<label>City<input name="city" required value="<?=e($pharmacy['city']??'')?>"></label>
<label>Phone<input name="phone" required value="<?=e($pharmacy['phone']??'')?>"></label>
<label>Contact email<input type="email" name="email" value="<?=e($pharmacy['email']??current_user()['email'])?>"></label>
<label>Opening hours<input name="opening_hours" placeholder="9:00 AM – 9:00 PM" value="<?=e($pharmacy['opening_hours']??'')?>"></label>
<div class="form-row"><label>Latitude<input name="latitude" type="number" step="any" value="<?=e(isset($pharmacy['latitude'])?(string)$pharmacy['latitude']:'')?>"></label><label>Longitude<input name="longitude" type="number" step="any" value="<?=e(isset($pharmacy['longitude'])?(string)$pharmacy['longitude']:'')?>"></label></div>
<p class="small muted">Use coordinates from a trusted map source for accurate map placement.</p>
<label>Description<textarea name="description" rows="3"><?=e($pharmacy['description']??'')?></textarea></label>
<button class="btn">Save pharmacy details</button></form></section>
<?php else: ?><section class="panel"><h2>Pharmacy details</h2><p class="muted">Only the pharmacy owner can change profile details.</p></section><?php endif; ?>
<section class="panel"><h2>Add medicine listing</h2>
<?php if(!$pharmacy): ?><div class="notice">Save pharmacy details first. Then you can add medicine listings.</div><?php else: ?>
<form method="post" class="stack-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add_medicine">
<label>Medicine name<input name="medicine_name" maxlength="150" required></label><label>Category<input name="category" maxlength="100" placeholder="e.g. Analgesic"></label><label>Minimum stock level<input type="number" name="minimum_stock_level" min="0" step="1" value="5" required></label><label>Notes / description<input name="medicine_description" maxlength="255"></label><label>Price (optional, ₹)<input name="price" type="number" min="0" step=".01"></label>
<label class="check-label"><input type="checkbox" name="in_stock" checked> Mark as listed in stock</label><button class="btn">Add medicine</button></form><?php endif; ?>
</section></div>
<section class="panel table-panel"><div class="dashboard-panel-head"><div><h2>Your medicine inventory</h2><p class="small muted">Search medicines and filter stock status.</p></div><div class="inventory-toolbar"><input id="inventory-search" type="search" placeholder="Search medicines, category, batch"><select id="inventory-status"><option value="">All statuses</option><option value="in-stock">In Stock</option><option value="low-stock">Low Stock</option><option value="out-of-stock">Out of Stock</option></select></div></div><?php if(!$medicines): ?><p class="muted">No medicine listings added yet.</p><?php else: ?>
<div class="stock-list"><?php foreach($medicines as $m): ?>
<?php $batches=$batchesByMedicine[$m['id']]??[]; $usableQuantity=0; foreach($batches as $batchForTotal){if(!$batchForTotal['expiry_date']||$batchForTotal['expiry_date']>=date('Y-m-d'))$usableQuantity+=(int)$batchForTotal['quantity'];} $minimum=(int)$m['minimum_stock_level']; $medicineStatus=$usableQuantity===0?'Out of Stock':($usableQuantity<=$minimum?'Low Stock':'In Stock'); ?>
<article class="stock-item inventory-item" data-status="<?=e(strtolower(str_replace(' ','-',$medicineStatus)))?>" data-search="<?=e(strtolower($m['name'].' '.($m['category']??'').' '.implode(' ',array_column($batches,'batch_number'))))?>">
<div class="stock-item-heading"><div><h3><?=e($m['name'])?></h3><p class="muted small"><?=e($m['category']??'Uncategorized')?> · <?=number_format($usableQuantity)?> usable units · minimum <?=$minimum?></p><?php if($m['description']): ?><p class="muted small"><?=e($m['description'])?></p><?php endif; ?></div><div class="inline-actions"><span class="status-pill stock-<?=e(stock_status_class($medicineStatus))?>"><?=e($medicineStatus)?></span><form method="post" onsubmit="return confirm('Delete this listing and its stock history?')"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_medicine"><input type="hidden" name="medicine_id" value="<?=(int)$m['id']?>"><button class="small-button danger-button">Delete</button></form></div></div>
<details class="stock-add"><summary class="text-button">Edit medicine details</summary><form method="post" class="stock-edit-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="update_medicine"><input type="hidden" name="medicine_id" value="<?=(int)$m['id']?>"><label>Medicine name<input name="medicine_name" maxlength="150" required value="<?=e($m['name'])?>"></label><label>Category<input name="category" maxlength="100" value="<?=e($m['category']??'')?>"></label><label>Minimum stock level<input type="number" name="minimum_stock_level" min="0" step="1" required value="<?=$minimum?>"></label><label>Description<input name="medicine_description" maxlength="255" value="<?=e($m['description']??'')?>"></label><label>Listing price (₹)<input type="number" name="price" min="0" step=".01" value="<?=e($m['price']===null?'':(string)$m['price'])?>"></label><button class="small-button">Save medicine details</button></form></details>
<?php if($batches): ?><div class="table-scroll"><table><thead><tr><th>Batch</th><th>Expiry</th><th>Qty</th><th>Price</th><th>Stock status</th><th>Updated</th><th>Edit batch</th></tr></thead><tbody>
<?php foreach($batches as $batch): $batchStatus=stock_status_for((int)$batch['quantity'],$minimum,$batch['expiry_date']); ?><tr><td><?=e($batch['batch_number'])?></td><td><?=e($batch['expiry_date']??'Not set')?></td><td><?=(int)$batch['quantity']?></td><td>₹<?=number_format((float)$batch['unit_price'],2)?></td><td><span class="status-pill stock-<?=e(stock_status_class($batchStatus))?>"><?=e($batchStatus)?></span></td><td><?=e($batch['last_update'])?></td><td><details><summary class="text-button">Edit</summary><form method="post" class="stock-edit-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save_stock"><input type="hidden" name="medicine_id" value="<?=(int)$m['id']?>"><input type="hidden" name="stock_id" value="<?=(int)$batch['id']?>"><label>Batch number<input name="batch_number" maxlength="100" required value="<?=e($batch['batch_number'])?>"></label><label>Expiry date<input type="date" name="expiry_date" value="<?=e($batch['expiry_date']??'')?>"></label><label>Quantity<input type="number" name="quantity" min="0" step="1" required value="<?=(int)$batch['quantity']?>"></label><label>Unit price (₹)<input type="number" name="unit_price" min="0" step=".01" required value="<?=e((string)$batch['unit_price'])?>"></label><button class="small-button">Save changes</button></form></details></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><p class="muted small">No batch stock entered. Customers will see that availability has not been reported.</p><?php endif; ?>
<details class="stock-add"><summary class="text-button">Add batch stock</summary><form method="post" class="stock-edit-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save_stock"><input type="hidden" name="medicine_id" value="<?=(int)$m['id']?>"><label>Batch number<input name="batch_number" maxlength="100" required></label><label>Expiry date<input type="date" name="expiry_date"></label><label>Quantity<input type="number" name="quantity" min="0" step="1" required></label><label>Unit price (₹)<input type="number" name="unit_price" min="0" step=".01" required value="<?=e($m['price']===null?'0.00':(string)$m['price'])?>"></label><button class="small-button">Save batch stock</button></form></details>
</article><?php endforeach; ?></div><?php endif; ?></section>
<?php layout_end(); ?>
