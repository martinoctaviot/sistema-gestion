<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'delete_orden_trabajo')) {
  header('Location: ../ordenes_trabajo.php?tab=ver');
  exit;
}

try { $db = (new Database())->getConnection(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {
  header('Location: ../ordenes_trabajo.php?tab=ver&deleted=0'); exit;
}

$ordenId = (int)($_POST['id'] ?? 0);
if ($ordenId <= 0) { header('Location: ../ordenes_trabajo.php?tab=ver&deleted=0'); exit; }

try {
  $db->beginTransaction();
  // Eliminar imágenes físicas
  $st = $db->prepare('SELECT ruta FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id');
  $st->execute([':id'=>$ordenId]);
  $imgs = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
  foreach ($imgs as $ruta) { $abs = __DIR__ . '/../' . ltrim((string)$ruta, '/'); if (is_file($abs)) { @unlink($abs); } }
  // Borrar registros
  $db->prepare('DELETE FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id')->execute([':id'=>$ordenId]);
  $db->prepare('DELETE FROM orden_trabajo_tecnicos WHERE orden_trabajo_id = :id')->execute([':id'=>$ordenId]);
  $db->prepare('DELETE FROM orden_trabajo_materiales WHERE orden_trabajo_id = :id')->execute([':id'=>$ordenId]);
  $db->prepare('DELETE FROM ordenes_trabajo WHERE id = :id')->execute([':id'=>$ordenId]);
  $db->commit();
  header('Location: ../ordenes_trabajo.php?tab=ver&deleted=1');
  exit;
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  header('Location: ../ordenes_trabajo.php?tab=ver&deleted=0');
  exit;
}
?>

