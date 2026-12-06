<?php
require_once 'config.php';
if (logged_in()) { header('Location: index.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $name = trim($_POST['name'] ?? ''); $email = strtolower(trim($_POST['email'] ?? ''));
    $phone = trim($_POST['phone'] ?? ''); $password = $_POST['password'] ?? '';
    $role = ($_POST['role'] ?? 'user') === 'pharmacy' ? 'pharmacy' : 'user';
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
        $error = 'Enter your name, a valid email, and a password of at least 8 characters.';
    } else {
        try {
            $s = db()->prepare('INSERT INTO users(name,email,phone,password_hash,role) VALUES(?,?,?,?,?)');
            $s->execute([$name,$email,$phone,password_hash($password,PASSWORD_DEFAULT),$role]);
            $_SESSION['user'] = ['id'=>(int)db()->lastInsertId(),'name'=>$name,'email'=>$email,'role'=>$role];
            flash($role === 'pharmacy' ? 'Account created. Add your pharmacy details in the pharmacy panel.' : 'Welcome to Medimap!');
            $destination = $role === 'pharmacy' ? 'pharmacy_dashboard.php' : 'index.php';
            if ($role === 'user' && preg_match('/^messages\.php(?:\?|$)/', $_SESSION['after_login'] ?? '')) {
                $destination = $_SESSION['after_login'];
            }
            unset($_SESSION['after_login']);
            header('Location: ' . $destination); exit;
        } catch (PDOException $ex) { $error = 'That email is already registered. Please log in instead.'; }
    }
}
layout_start('Create account');
?>
<div class="auth-wrap"><div class="auth-card"><span class="eyebrow">JOIN MEDIMAP</span><h1>Create your account</h1><p class="muted">Find local pharmacies or manage a pharmacy listing.</p>
<?php if($error): ?><div class="alert error"><?=e($error)?></div><?php endif; ?>
<form method="post" class="stack-form">
<input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
<label>Full name<input name="name" required maxlength="100" value="<?=e($_POST['name']??'')?>"></label>
<label>Email address<input type="email" name="email" required value="<?=e($_POST['email']??'')?>"></label>
<label>Phone number<input name="phone" maxlength="20" value="<?=e($_POST['phone']??'')?>"></label>
<label>Password (minimum 8 characters)<input type="password" name="password" minlength="8" required></label>
<label>Account type<select name="role"><option value="user">User</option><option value="pharmacy" <?=($_POST['role']??'')==='pharmacy'?'selected':''?>>Pharmacy owner</option></select></label>
<button class="btn btn-wide">Create account</button>
</form><p class="auth-foot">Already registered? <a href="login.php">Log in</a></p></div></div>
<?php layout_end(); ?>
