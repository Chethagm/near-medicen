
<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not found.');
}

require 'config.php';

$name = 'Medimap Admin';
$email = 'admin@medimap.local';
$password = 'Admin@123';

$stmt = db()->prepare(
    "INSERT INTO users(name,email,password_hash,role)
     VALUES(?,?,?,'admin')
     ON DUPLICATE KEY UPDATE
     password_hash=VALUES(password_hash),
     role='admin'"
);

$stmt->execute([
    $name,
    $email,
    password_hash($password, PASSWORD_DEFAULT)
]);

echo 'Admin account created successfully.';
