<?php
require_once 'config.php';
if (!logged_in()) {
    $returnUrl = 'messages.php';
    $pharmacyId = filter_var($_GET['pharmacy'] ?? null, FILTER_VALIDATE_INT);
    $medicineName = input_string($_GET, 'medicine');
    if ($pharmacyId && $pharmacyId > 0) $returnUrl .= '?pharmacy=' . $pharmacyId;
    if ($medicineName !== '' && strlen($medicineName) <= 150) {
        $returnUrl .= ($pharmacyId ? '&' : '?') . 'medicine=' . rawurlencode($medicineName);
    }
    $_SESSION['after_login'] = $returnUrl;
    header('Location: login.php');
    exit;
}
require_role('user');
header('Cache-Control: no-store, private');
verify_csrf();
$customerId = (int)current_user()['id'];

if (($_GET['poll'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $noticeQuery = db()->prepare('SELECT COUNT(*) FROM customer_notifications WHERE user_id=? AND read_at IS NULL');
    $noticeQuery->execute([$customerId]);
    echo json_encode(['unread' => (int)$noticeQuery->fetchColumn()]);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_request') {
    $pharmacyId = filter_var($_POST['pharmacy_id'] ?? null, FILTER_VALIDATE_INT);
    $medicineName = input_string($_POST, 'medicine_name');
    $quantity = filter_var($_POST['requested_quantity'] ?? null, FILTER_VALIDATE_INT);
    $customerMessage = input_string($_POST, 'customer_message');

    if (!$pharmacyId || $medicineName === '' || strlen($medicineName) > 150) {
        $error = 'Choose a pharmacy and enter a medicine name (up to 150 characters).';
    } elseif ($quantity === false || $quantity < 1 || $quantity > 1000000) {
        $error = 'Requested quantity must be a whole number from 1 to 1,000,000.';
    } elseif ($customerMessage === '' || strlen($customerMessage) > 1000) {
        $error = 'Enter a message of up to 1,000 characters.';
    } else {
        $pdo = db();
        $pharmacyQuery = $pdo->prepare('SELECT id FROM pharmacies WHERE id=? AND is_approved=1');
        $pharmacyQuery->execute([$pharmacyId]);
        if (!$pharmacyQuery->fetch()) {
            $error = 'That pharmacy is unavailable. Please choose an approved pharmacy.';
        } else {
            $pdo->beginTransaction();
            try {
                $matchingQuery = $pdo->prepare('SELECT id FROM medicines WHERE pharmacy_id=? AND LOWER(name)=LOWER(?) ORDER BY id');
                $matchingQuery->execute([$pharmacyId, $medicineName]);
                $matchingMedicineIds = array_map('intval', $matchingQuery->fetchAll(PDO::FETCH_COLUMN));
                $availableQuantity = 0;
                if ($matchingMedicineIds) {
                    $medicinePlaceholders = implode(',', array_fill(0, count($matchingMedicineIds), '?'));
                    $stockQuery = $pdo->prepare(
                        "SELECT quantity FROM medicine_stock
                         WHERE pharmacy_id=? AND medicine_id IN ($medicinePlaceholders)
                           AND (expiry_date IS NULL OR expiry_date>=CURDATE()) FOR UPDATE"
                    );
                    $stockQuery->execute(array_merge([$pharmacyId], $matchingMedicineIds));
                    foreach ($stockQuery->fetchAll() as $batch) $availableQuantity += (int)$batch['quantity'];
                }
                if ($availableQuantity >= $quantity) $availability = 'In Stock';
                elseif ($availableQuantity === 0) $availability = 'Out of Stock';
                else $availability = 'Insufficient';

                $insert = $pdo->prepare(
                    'INSERT INTO pharmacy_messages(customer_id,pharmacy_id,medicine_id,medicine_name,requested_quantity,customer_message,availability_status,available_quantity)
                     VALUES(?,?,?,?,?,?,?,?)'
                );
                $medicineId = count($matchingMedicineIds) === 1 ? $matchingMedicineIds[0] : null;
                $insert->execute([$customerId, $pharmacyId, $medicineId, $medicineName, $quantity, $customerMessage, $availability, $availableQuantity]);
                $pdo->commit();
                flash('Your request was sent. The pharmacy can reply in your message history.');
                header('Location: messages.php'); exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Unable to save pharmacy message: ' . $ex->getMessage());
                $error = 'Unable to send your request right now. Please try again.';
            }
        }
    }
}

$pharmacyQuery = db()->query('SELECT id,name,city FROM pharmacies WHERE is_approved=1 ORDER BY name');
$pharmacies = $pharmacyQuery->fetchAll();
$unreadQuery = db()->prepare(
    'SELECT n.id,n.notification_text,n.created_at,p.name AS pharmacy_name
     FROM customer_notifications n
     INNER JOIN pharmacy_messages m ON m.id=n.message_id
     INNER JOIN pharmacies p ON p.id=m.pharmacy_id
     WHERE n.user_id=? AND n.read_at IS NULL ORDER BY n.id DESC'
);
$unreadQuery->execute([$customerId]);
$newNotifications = $unreadQuery->fetchAll();
if ($newNotifications) {
    $markRead = db()->prepare('UPDATE customer_notifications SET read_at=CURRENT_TIMESTAMP WHERE user_id=? AND read_at IS NULL');
    $markRead->execute([$customerId]);
}
$historyQuery = db()->prepare(
    'SELECT m.*,p.name AS pharmacy_name
     FROM pharmacy_messages m INNER JOIN pharmacies p ON p.id=m.pharmacy_id
     WHERE m.customer_id=? ORDER BY m.id DESC LIMIT 100'
);
$historyQuery->execute([$customerId]);
$history = $historyQuery->fetchAll();
$selectedPharmacy = filter_var($_POST['pharmacy_id'] ?? $_GET['pharmacy'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$selectedMedicine = input_string($_POST, 'medicine_name');
if ($selectedMedicine === '') $selectedMedicine = input_string($_GET, 'medicine');
layout_start('My pharmacy messages');
?>
<div class="page-heading"><div><span class="eyebrow">CUSTOMER MESSAGES</span><h1>Ask a pharmacy</h1><p class="muted">Requests check the pharmacy's reported, unexpired stock. Sending a request does not reserve medicine or reduce inventory.</p></div></div>
<?php if($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<?php foreach($newNotifications as $notification): ?><div class="alert message-notification"><?=e($notification['notification_text'])?> · <?=e($notification['pharmacy_name'])?></div><?php endforeach; ?>
<section class="panel message-compose"><h2>Send a medicine request</h2>
<?php if(!$pharmacies): ?><p class="muted">There are no approved pharmacies available yet.</p><?php else: ?>
<p class="small muted">Enter the medicine name as listed by that pharmacy for the stock check to match it.</p>
<form method="post" class="stack-form">
<input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="send_request">
<label>Pharmacy<select name="pharmacy_id" required><option value="">Choose a pharmacy</option><?php foreach($pharmacies as $pharmacy): ?><option value="<?=(int)$pharmacy['id']?>" <?=((int)$pharmacy['id']===$selectedPharmacy?'selected':'')?>><?=e($pharmacy['name'].' · '.$pharmacy['city'])?></option><?php endforeach; ?></select></label>
<label>Medicine name<input name="medicine_name" maxlength="150" required value="<?=e($selectedMedicine)?>" placeholder="Enter the medicine name"></label>
<label>Quantity required<input type="number" name="requested_quantity" min="1" max="1000000" step="1" required value="<?=e(input_string($_POST,'requested_quantity'))?>"></label>
<label>Message to pharmacy<textarea name="customer_message" maxlength="1000" rows="3" required placeholder="Ask about availability or collection"><?=e(input_string($_POST,'customer_message'))?></textarea></label>
<button class="btn">Send request</button>
</form><?php endif; ?></section>
<section class="panel"><div class="section-head"><div><span class="eyebrow">YOUR REQUESTS</span><h2>Message history</h2></div></div>
<p id="customer-refresh-status" class="small muted" role="status">New pharmacy replies are checked every 10 seconds while this page is open.</p>
<?php if(!$history): ?><p class="muted">You haven't sent any pharmacy requests yet.</p><?php else: ?><div class="message-list" id="customer-message-list">
<?php foreach($history as $message): ?><article class="message-card">
<div class="message-card-heading"><div><h3><?=e($message['pharmacy_name'])?></h3><span class="muted small"><?=e(date('d M Y, g:i A',strtotime($message['created_at'])))?></span></div><span class="status-pill stock-<?=e(stock_status_class($message['availability_status']))?>"><?=e(request_availability_label($message['availability_status']))?></span></div>
<p><strong><?=e($message['medicine_name'])?></strong> · Requested: <?=(int)$message['requested_quantity']?> · Available when requested: <?=(int)$message['available_quantity']?></p>
<p><?=nl2br(e($message['customer_message']))?></p>
<p class="small muted">Request status: <?=e(ucfirst(str_replace('_',' ',$message['status'])))?></p>
<?php if($message['pharmacy_reply']): ?><div class="pharmacy-reply"><strong>Pharmacy reply</strong><p><?=nl2br(e($message['pharmacy_reply']))?></p><?php if($message['reply_price']!==null): ?><p>Quoted price: ₹<?=number_format((float)$message['reply_price'],2)?></p><?php endif; ?><?php if($message['collection_instructions']): ?><p>Collection instructions: <?=nl2br(e($message['collection_instructions']))?></p><?php endif; ?><p class="small muted">Reply received <?=e(date('d M Y, g:i A',strtotime($message['replied_at'])))?></p></div><?php else: ?><p class="small muted">Waiting for the pharmacy to reply.</p><?php endif; ?>
</article><?php endforeach; ?></div><?php endif; ?></section>
<div class="notice">Availability is checked against pharmacy-reported stock at request time and is not a reservation or live guarantee. The pharmacy must confirm before collection. For urgent or emergency care, contact local emergency services.</div>
<script>window.MEDIMAP_CUSTOMER_POLL = true;</script>
<?php layout_end(); ?>
