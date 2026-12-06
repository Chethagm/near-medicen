<?php
require_once 'config.php';
require_role('pharmacy');
header('Cache-Control: no-store, private');
verify_csrf();
$userId = (int)current_user()['id'];
$pharmacy = pharmacy_for_user($userId);
if (!$pharmacy) {
    http_response_code(403);
    exit('Create your pharmacy listing before viewing customer messages.');
}
$pharmacyId = (int)$pharmacy['id'];

if (($_GET['poll'] ?? '') === '1') {
    header('Content-Type: application/json; charset=utf-8');
    $latestQuery = db()->prepare('SELECT COALESCE(MAX(id),0) FROM pharmacy_messages WHERE pharmacy_id=?');
    $latestQuery->execute([$pharmacyId]);
    echo json_encode(['latest_id' => (int)$latestQuery->fetchColumn()]);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$messageId || $messageId < 1) {
        $error = 'Choose a valid customer request.';
    } elseif ($action === 'reply') {
        $reply = input_string($_POST, 'pharmacy_reply');
        $price = input_string($_POST, 'reply_price');
        $instructions = input_string($_POST, 'collection_instructions');
        if ($reply === '' || strlen($reply) > 1000 || strlen($instructions) > 1000) {
            $error = 'Enter a reply and keep each response field within 1,000 characters.';
        } elseif ($price !== '' && !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $price)) {
            $error = 'Enter a valid non-negative quoted price.';
        } else {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare('SELECT id,customer_id,status FROM pharmacy_messages WHERE id=? AND pharmacy_id=? FOR UPDATE');
                $lock->execute([$messageId, $pharmacyId]);
                $message = $lock->fetch();
                if (!$message) throw new RuntimeException('Customer request not found.');
                if ($message['status'] === 'dispensed') throw new RuntimeException('This request has already been marked as dispensed.');
                $update = $pdo->prepare('UPDATE pharmacy_messages SET pharmacy_reply=?,reply_price=?,collection_instructions=?,status=\'replied\',replied_at=CURRENT_TIMESTAMP WHERE id=? AND pharmacy_id=?');
                $update->execute([$reply, $price === '' ? null : $price, $instructions === '' ? null : $instructions, $messageId, $pharmacyId]);
                $replyHistory = $pdo->prepare('INSERT INTO pharmacy_replies(message_id,pharmacy_id,replied_by,reply_text,quoted_price,collection_instructions) VALUES(?,?,?,?,?,?)');
                $replyHistory->execute([$messageId,$pharmacyId,$userId,$reply,$price===''?null:$price,$instructions===''?null:$instructions]);
                $notice = $pdo->prepare('INSERT INTO customer_notifications(user_id,message_id,notification_text) VALUES(?,?,?)');
                $notice->execute([(int)$message['customer_id'], $messageId, 'The pharmacy replied to your medicine request.']);
                $pdo->commit();
                flash('Your reply was sent and the customer was notified.');
                header('Location: pharmacy_messages.php'); exit;
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($ex instanceof RuntimeException) $error = $ex->getMessage();
                else {
                    error_log('Unable to save pharmacy reply: ' . $ex->getMessage());
                    $error = 'Unable to send the reply right now. Please try again.';
                }
            }
        }
    } elseif ($action === 'dispense') {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $requestQuery = $pdo->prepare('SELECT * FROM pharmacy_messages WHERE id=? AND pharmacy_id=? FOR UPDATE');
            $requestQuery->execute([$messageId, $pharmacyId]);
            $request = $requestQuery->fetch();
            if (!$request) throw new RuntimeException('Customer request not found.');
            if ($request['status'] === 'dispensed') throw new RuntimeException('This request has already been marked as dispensed.');
            if ($request['status'] !== 'replied') throw new RuntimeException('Reply to the customer before recording a dispensing.');

            if ($request['medicine_id'] !== null) {
                $stockQuery = $pdo->prepare(
                    'SELECT s.id,s.medicine_id,s.quantity,s.unit_price,s.expiry_date,m.minimum_stock_level
                     FROM medicine_stock s INNER JOIN medicines m ON m.id=s.medicine_id AND m.pharmacy_id=s.pharmacy_id
                     WHERE s.pharmacy_id=? AND s.medicine_id=?
                       AND (s.expiry_date IS NULL OR s.expiry_date>=CURDATE())
                     ORDER BY s.expiry_date IS NULL,s.expiry_date,s.id FOR UPDATE'
                );
                $stockQuery->execute([$pharmacyId, $request['medicine_id']]);
            } else {
                $stockQuery = $pdo->prepare(
                    'SELECT s.id,s.medicine_id,s.quantity,s.unit_price,s.expiry_date,m.minimum_stock_level
                     FROM medicine_stock s INNER JOIN medicines m ON m.id=s.medicine_id AND m.pharmacy_id=s.pharmacy_id
                     WHERE s.pharmacy_id=? AND LOWER(m.name)=LOWER(?)
                       AND (s.expiry_date IS NULL OR s.expiry_date>=CURDATE())
                     ORDER BY s.expiry_date IS NULL,s.expiry_date,s.id FOR UPDATE'
                );
                $stockQuery->execute([$pharmacyId, $request['medicine_name']]);
            }
            $batches = $stockQuery->fetchAll();
            $available = array_sum(array_map(static function ($batch) { return (int)$batch['quantity']; }, $batches));
            $required = (int)$request['requested_quantity'];
            if ($available < $required) throw new RuntimeException('Not enough unexpired stock remains to complete this request. Update the customer before dispensing.');

            $updateStock = $pdo->prepare('UPDATE medicine_stock SET quantity=?,status=? WHERE id=? AND pharmacy_id=?');
            $history = $pdo->prepare(
                'INSERT INTO medicine_stock_history(stock_id,medicine_id,pharmacy_id,changed_by,previous_quantity,new_quantity,delta_quantity,previous_price,new_price,notes)
                 VALUES(?,?,?,?,?,?,?,?,?,?)'
            );
            $movement = $pdo->prepare(
                'INSERT INTO stock_movements(pharmacy_id,medicine_id,stock_id,changed_by,movement_type,quantity_before,quantity_after,quantity_delta,notes)
                 VALUES(?,?,?,?,?,?,?,?,?)'
            );
            $remaining = $required;
            foreach ($batches as $batch) {
                if ($remaining === 0) break;
                $taken = min($remaining, (int)$batch['quantity']);
                $newQuantity = (int)$batch['quantity'] - $taken;
                $newStatus = stock_status_for($newQuantity, (int)$batch['minimum_stock_level'], $batch['expiry_date']);
                $updateStock->execute([$newQuantity, $newStatus, $batch['id'], $pharmacyId]);
                $history->execute([
                    $batch['id'], $batch['medicine_id'], $pharmacyId, $userId, $batch['quantity'],
                    $newQuantity, -$taken, $batch['unit_price'], $batch['unit_price'],
                    'Dispensed for customer request #' . $messageId
                ]);
                $movement->execute([
                    $pharmacyId,$batch['medicine_id'],$batch['id'],$userId,'dispensed',
                    $batch['quantity'],$newQuantity,-$taken,'Dispensed for customer request #' . $messageId
                ]);
                $remaining -= $taken;
            }
            $updateRequest = $pdo->prepare('UPDATE pharmacy_messages SET status=\'dispensed\' WHERE id=? AND pharmacy_id=?');
            $updateRequest->execute([$messageId, $pharmacyId]);
            $notice = $pdo->prepare('INSERT INTO customer_notifications(user_id,message_id,notification_text) VALUES(?,?,?)');
            $notice->execute([(int)$request['customer_id'], $messageId, 'The pharmacy marked your request as dispensed.']);
            $pdo->commit();
            flash('Dispensing recorded and stock updated.');
            header('Location: pharmacy_messages.php'); exit;
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($ex instanceof RuntimeException) $error = $ex->getMessage();
            else {
                error_log('Unable to record medicine dispensing: ' . $ex->getMessage());
                $error = 'Unable to record dispensing. Stock was not changed; please try again.';
            }
        }
    }
}

$messagesQuery = db()->prepare(
    'SELECT m.*,u.name AS customer_name
     FROM pharmacy_messages m INNER JOIN users u ON u.id=m.customer_id
     WHERE m.pharmacy_id=? ORDER BY m.id DESC LIMIT 100'
);
$messagesQuery->execute([$pharmacyId]);
$messages = $messagesQuery->fetchAll();
$latestId = $messages ? (int)$messages[0]['id'] : 0;
layout_start('Customer messages');
?>
<div class="page-heading"><div><span class="eyebrow">PHARMACY INBOX</span><h1>Customer requests</h1><p class="muted">New requests are checked against your unexpired batch stock. Inventory changes only when you record a dispensing.</p></div></div>
<p><a class="btn btn-light" href="pharmacy.php">Manage medicine stock</a></p>
<?php if($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<p class="small muted" id="inbox-refresh-status" role="status">Inbox checks for new requests every 10 seconds while this page is open.</p>
<?php if(!$messages): ?><section class="panel"><p class="muted">No customer requests yet.</p></section><?php else: ?>
<div class="message-list" id="pharmacy-message-list">
<?php foreach($messages as $message): ?><article class="message-card" id="request-<?=(int)$message['id']?>" data-message-id="<?=(int)$message['id']?>">
<div class="message-card-heading"><div><h2><?=e($message['medicine_name'])?></h2><span class="muted small">Request #<?=(int)$message['id']?> · from <?=e($message['customer_name'])?> · <?=e(date('d M Y, g:i A',strtotime($message['created_at'])))?></span></div><span class="status-pill stock-<?=e(stock_status_class($message['availability_status']))?>"><?=e(request_availability_label($message['availability_status']))?></span></div>
<p><strong>Requested:</strong> <?=(int)$message['requested_quantity']?> · <strong>Available when requested:</strong> <?=(int)$message['available_quantity']?></p>
<details class="request-details"><summary class="text-button">View details</summary><p><?=nl2br(e($message['customer_message']))?></p></details>
<p class="small muted">Request status: <?=e(ucfirst(str_replace('_',' ',$message['status'])))?></p>
<?php if($message['status']==='dispensed'): ?><div class="notice">Dispensing recorded; stock was deducted and the history was updated.</div>
<?php else: ?><details class="message-reply" <?=($message['status']==='awaiting_pharmacy'?'open':'')?>><summary class="text-button"><?=$message['status']==='replied'?'Update reply':'Reply to customer'?></summary>
<form method="post" class="stack-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="reply"><input type="hidden" name="message_id" value="<?=(int)$message['id']?>">
<label>Availability reply<textarea name="pharmacy_reply" maxlength="1000" required placeholder="Confirm availability and explain next steps"><?=e($message['pharmacy_reply']??'')?></textarea></label>
<label>Quoted price (₹, optional)<input type="number" name="reply_price" min="0" step=".01" value="<?=e($message['reply_price']===null?'':(string)$message['reply_price'])?>"></label>
<label>Collection instructions (optional)<textarea name="collection_instructions" maxlength="1000" rows="2"><?=e($message['collection_instructions']??'')?></textarea></label>
<button class="btn">Send reply</button></form></details>
<?php if($message['status']==='replied'): ?><form method="post" class="dispense-form" onsubmit="return confirm('Record this request as dispensed and deduct the requested quantity from stock?')"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="dispense"><input type="hidden" name="message_id" value="<?=(int)$message['id']?>"><button class="small-button">Record confirmed dispensing</button></form><?php endif; ?>
<?php endif; ?></article><?php endforeach; ?></div><?php endif; ?>
<script>window.MEDIMAP_PHARMACY_POLL = <?=json_encode($latestId)?>;</script>
<?php layout_end(); ?>
