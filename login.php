<?php
require_once 'config.php';
if (logged_in()) { header('Location: index.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim($_POST['email'] ?? '')); $password = $_POST['password'] ?? '';
    $s = db()->prepare('SELECT id,name,email,password_hash,role FROM users WHERE email=? LIMIT 1'); $s->execute([$email]); $u = $s->fetch();
    if ($u && password_verify($password, $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = ['id'=>(int)$u['id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role']];
        flash('You are now logged in.');
        $destination = $u['role']==='admin'?'admin.php':($u['role']==='pharmacy'?'pharmacy_dashboard.php':'index.php');
        if ($u['role'] === 'user' && preg_match('/^messages\.php(?:\?|$)/', $_SESSION['after_login'] ?? '')) {
            $destination = $_SESSION['after_login'];
        }
        unset($_SESSION['after_login']);
        header('Location: ' . $destination); exit;
    }
    $error = 'Email or password is incorrect.';
}
layout_start('Login');
?>
<div class="auth-wrap"><div class="auth-card"><span class="eyebrow">WELCOME BACK</span><h1>Log in to Medimap</h1><p class="muted">Your local pharmacy directory.</p>
<?php if($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<form method="post" class="stack-form"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
<label>Email address<input type="email" name="email" required autocomplete="username"></label>
<label>Password<input type="password" name="password" required autocomplete="current-password"></label>
<button class="btn btn-wide">Log in</button></form>
<p class="auth-foot">New to Medimap? <a href="register.php">Create an account</a></p>
<div class="notice"><strong>Admin setup:</strong> Import schema.sql and use the admin account created by setup. If the seeded password does not work, create/reset it using the SQL instructions in README.md.</div>
</div></div>
<?php layout_end(); ?>
