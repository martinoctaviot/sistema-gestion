<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) {
  $isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');
  if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok'=>false]); exit; }
  header('Location: ../login.php'); exit;
}

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'delete_requerimiento')) {
  header('Location: ../requerimientos.php?tab=ver');
  exit;
}

try { $db = (new Database())->getConnection(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {
  $isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');
  if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok'=>false]); exit; }
  header('Location: ../requerimientos.php?tab=ver&deleted=0'); exit;
}

$reqId = (int)($_POST['id'] ?? 0);
$ok = false;
if ($reqId > 0) {
  try {
    $db->beginTransaction();
    // Adjuntos físicos
    $stA = $db->prepare('SELECT ruta FROM requerimiento_adjuntos WHERE requerimiento_id = :id');
    $stA->execute([':id' => $reqId]);
    $rutas = $stA->fetchAll(PDO::FETCH_COLUMN) ?: [];
    foreach ($rutas as $ruta) {
      $abs = __DIR__ . '/../' . ltrim((string)$ruta, '/');
      if (is_file($abs)) { @unlink($abs); }
    }
    // Borrar adjuntos y responsables
    $db->prepare('DELETE FROM requerimiento_adjuntos WHERE requerimiento_id = :id')->execute([':id' => $reqId]);
    $db->prepare('DELETE FROM requerimiento_responsables WHERE requerimiento_id = :id')->execute([':id' => $reqId]);
    // Borrar requerimiento
    $db->prepare('DELETE FROM requerimientos WHERE id = :id')->execute([':id' => $reqId]);
    $db->commit();
    $ok = true;
  } catch (Throwable $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    $ok = false;
  }
}

$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');
if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok' => $ok]); exit; }
if ($ok) { header('Location: ../requerimientos.php?tab=ver&deleted=1'); exit; }
header('Location: ../requerimientos.php?tab=detalle&id=' . max(0,$reqId) . '&deleted=0');
exit;
?>

