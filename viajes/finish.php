<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'finish_viaje')) {
  header('Location: ../viajes.php?tab=ver');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  header('Location: ../viajes.php?tab=ver');
  exit;
}

$viaje_id = (int)($_POST['id'] ?? 0);
$km_final = isset($_POST['kilometraje_final']) ? (int)$_POST['kilometraje_final'] : null;
$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');

$ok = false;
if ($viaje_id > 0) {
  try {
    // validar km_final > km_inicial si viene
    if ($km_final !== null) {
      $st = $db->prepare('SELECT kilometraje_inicial FROM viajes WHERE id = :id');
      $st->execute([':id' => $viaje_id]);
      $ki = (int)($st->fetchColumn() ?? 0);
      if ($km_final <= $ki) { 
        if ($isAjax) {
          header('Content-Type: application/json');
          echo json_encode(['ok' => false, 'msg' => 'Kilometraje final inválido']);
          exit;
        }
        header('Location: ../viajes.php?tab=detalle&id=' . $viaje_id . '&error=1');
        exit;
      }
      $stmt = $db->prepare('UPDATE viajes SET kilometraje_final = :kf, estado = "completado", completado_en = NOW() WHERE id = :id AND estado = "activo"');
      $stmt->execute([':id' => $viaje_id, ':kf' => $km_final]);
    } else {
      $stmt = $db->prepare('UPDATE viajes SET estado = "completado", completado_en = NOW() WHERE id = :id AND estado = "activo"');
      $stmt->execute([':id' => $viaje_id]);
    }
    $ok = $stmt->rowCount() > 0;
  } catch (Throwable $e) { 
    error_log('Error finalizando viaje: ' . $e->getMessage());
    $ok = false; 
  }
}

if ($isAjax) {
  header('Content-Type: application/json');
  echo json_encode(['ok' => $ok]);
  exit;
}

if ($ok) {
  header('Location: ../viajes.php?tab=detalle&id=' . $viaje_id);
  exit;
} else {
  header('Location: ../viajes.php?tab=detalle&id=' . $viaje_id . '&error=1');
  exit;
}
?>

