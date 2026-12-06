<?php
require_once 'config.php';
require_role('admin'); verify_csrf();
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=$_POST['action']??'';
    try {
        if($action==='approve'){ $s=db()->prepare('UPDATE pharmacies SET is_approved=? WHERE id=?');$s->execute([(int)($_POST['approved']??0),(int)($_POST['pharmacy_id']??0)]);flash('Pharmacy listing status updated.'); }
        elseif($action==='delete_pharmacy'){ $s=db()->prepare('DELETE FROM pharmacies WHERE id=?');$s->execute([(int)($_POST['pharmacy_id']??0)]);flash('Pharmacy listing deleted.'); }
        elseif($action==='delete_user'){ $id=(int)($_POST['user_id']??0); if($id===(int)current_user()['id'])throw new RuntimeException('You cannot delete your own admin account.');$s=db()->prepare("DELETE FROM users WHERE id=? AND role<>'admin'");$s->execute([$id]);flash('User deleted.'); }
        header('Location: admin.php');exit;
    } catch(Throwable $ex){$error=$ex instanceof RuntimeException?$ex->getMessage():'Unable to complete that action.';}
}
$stats=['users'=>(int)db()->query("SELECT COUNT(*) FROM users WHERE role='user'")->fetchColumn(),'pharmacies'=>(int)db()->query("SELECT COUNT(*) FROM pharmacies")->fetchColumn(),'medicines'=>(int)db()->query("SELECT COUNT(*) FROM medicines")->fetchColumn(),'pending'=>(int)db()->query("SELECT COUNT(*) FROM pharmacies WHERE is_approved=0")->fetchColumn()];
$pharmacies=db()->query('SELECT p.*,u.name AS owner_name FROM pharmacies p LEFT JOIN users u ON u.id=p.owner_id ORDER BY p.created_at DESC')->fetchAll();
$users=db()->query("SELECT id,name,email,phone,role,created_at FROM users ORDER BY created_at DESC")->fetchAll();
layout_start('Admin dashboard');
?>
<div class="page-heading"><div><span class="eyebrow">ADMINISTRATION</span><h1>Dashboard overview</h1><p class="muted">Manage user accounts and pharmacy directory listings.</p></div></div>
<?php if($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<div class="stats-grid"><div class="stat-card"><span>Registered users</span><strong><?=$stats['users']?></strong></div><div class="stat-card"><span>Pharmacies</span><strong><?=$stats['pharmacies']?></strong></div><div class="stat-card"><span>Medicine listings</span><strong><?=$stats['medicines']?></strong></div><div class="stat-card"><span>Pending approval</span><strong><?=$stats['pending']?></strong></div></div>
<section class="panel table-panel"><div class="section-head compact"><div><h2>Pharmacy listings</h2><p class="muted small">Approve or remove directory entries.</p></div></div>
<div class="table-scroll"><table><thead><tr><th>Pharmacy</th><th>Location</th><th>Contact</th><th>Status</th><th>Actions</th></tr></thead><tbody>
<?php foreach($pharmacies as $p): ?><tr><td><strong><?=e($p['name'])?></strong><br><span class="muted small"><?=e($p['owner_name']??'Admin/demo listing')?></span></td><td><?=e($p['address'])?><br><?=e($p['city'])?></td><td><?=e($p['phone'])?></td><td><span class="status-pill <?=$p['is_approved']?'':'off'?>"><?=$p['is_approved']?'Approved':'Pending'?></span></td><td><div class="inline-actions"><form method="post"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="approve"><input type="hidden" name="pharmacy_id" value="<?=(int)$p['id']?>"><input type="hidden" name="approved" value="<?=$p['is_approved']?0:1?>"><button class="small-button"><?=$p['is_approved']?'Unapprove':'Approve'?></button></form><form method="post" onsubmit="return confirm('Delete this pharmacy and its medicine listings?')"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_pharmacy"><input type="hidden" name="pharmacy_id" value="<?=(int)$p['id']?>"><button class="small-button danger-button">Delete</button></form></div></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<section class="panel table-panel"><h2>Registered accounts</h2><div class="table-scroll"><table><thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Role</th><th>Joined</th><th>Action</th></tr></thead><tbody>
<?php foreach($users as $u): ?><tr><td><?=e($u['name'])?></td><td><?=e($u['email'])?></td><td><?=e($u['phone']??'—')?></td><td><span class="status-pill"><?=e($u['role'])?></span></td><td><?=e($u['created_at'])?></td><td><?php if($u['role']!=='admin'): ?><form method="post" onsubmit="return confirm('Delete this account? Owned pharmacy listings may remain without an owner.')"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?=(int)$u['id']?>"><button class="small-button danger-button">Delete</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<?php layout_end(); ?>
