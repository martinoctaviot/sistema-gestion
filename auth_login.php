<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/config/database.php';

function fail($msg){
  $_SESSION['login_error'] = $msg;
  header('Location: login.php'); exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: login.php'); exit; }

$email = trim($_POST['email'] ?? '');
$pass  = (string)($_POST['password'] ?? '');
if ($email === '' || $pass === '') { fail('Completa tu correo y contraseña.'); }

try{
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

  $q = $db->prepare("SELECT id, nombre, email, password, avatar, rol FROM usuarios WHERE email = :e LIMIT 1");
  $q->execute([':e'=>$email]);
  $u = $q->fetch(PDO::FETCH_ASSOC);

  if (!$u || $u['password'] !== $pass) { fail('Credenciales inválidas.'); }

  $_SESSION['user_id'] = (int)$u['id'];
  $_SESSION['user_nombre'] = $u['nombre'];
  $_SESSION['user_email'] = $u['email'];
  $_SESSION['user_avatar'] = (string)($u['avatar'] ?? '');
  $_SESSION['user_rol'] = (string)($u['rol'] ?? '');

  $db->prepare("UPDATE usuarios SET ultimo_acceso = NOW() WHERE id=:id")->execute([':id'=>$u['id']]);

  header('Location: dashboard.php'); exit;

} catch (Throwable $e){
  fail('Error interno. Intenta nuevamente.');
}
