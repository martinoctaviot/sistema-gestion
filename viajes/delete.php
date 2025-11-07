<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'delete_viaje')) {
  header('Location: ../viajes.php?tab=ver');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  header('Location: ../viajes.php?tab=ver&deleted=0');
  exit;
}

$viaje_id = (int)($_POST['id'] ?? 0);
$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');

if ($viaje_id <= 0) {
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => false]);
    exit;
  }
  header('Location: ../viajes.php?tab=ver&deleted=0');
  exit;
}

try {
  $db->beginTransaction();
  
  // Eliminar imágenes físicas
  $st = $db->prepare('SELECT ruta FROM viaje_imagenes WHERE viaje_id = :id');
  $st->execute([':id' => $viaje_id]);
  $imgs = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
  foreach ($imgs as $ruta) {
    $abs = __DIR__ . '/../' . ltrim((string)$ruta, '/');
    if (is_file($abs)) {
      @unlink($abs);
    }
  }
  
  // Eliminar registros de imágenes
  $db->prepare('DELETE FROM viaje_imagenes WHERE viaje_id = :id')->execute([':id' => $viaje_id]);
  
  // Eliminar viaje
  $stmt = $db->prepare('DELETE FROM viajes WHERE id = :id');
  $stmt->execute([':id' => $viaje_id]);
  $ok = $stmt->rowCount() > 0;
  
  $db->commit();
  
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => $ok]);
    exit;
  }
  
  if ($ok) {
    header('Location: ../viajes.php?deleted=1');
    exit;
  } else {
    header('Location: ../viajes.php?tab=ver&deleted=0');
    exit;
  }
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  error_log('Error eliminando viaje: ' . $e->getMessage());
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => false]);
    exit;
  }
  header('Location: ../viajes.php?tab=ver&deleted=0');
  exit;
}
?>

