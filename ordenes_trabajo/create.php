<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'create_orden_trabajo')) {
  header('Location: ../ordenes_trabajo.php?tab=ingresar');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) { die('Error de conexión.'); }

$empresaId = (int)($_POST['empresa_id'] ?? 0);
$fechaTrabajo = (string)($_POST['fecha_trabajo'] ?? '');
$direccion = trim((string)($_POST['direccion_implementacion'] ?? ''));
$estado = (string)($_POST['estado'] ?? 'pendiente');
$codigoTrabajo = (string)($_POST['codigo_trabajo'] ?? '');
$requerimientoId = isset($_POST['requerimiento_id']) && $_POST['requerimiento_id'] !== '' ? (int)$_POST['requerimiento_id'] : null;
$contacto = trim((string)($_POST['contacto'] ?? ''));
$telefono = trim((string)($_POST['telefono'] ?? ''));
$latTecnico = isset($_POST['lat_tecnico']) && $_POST['lat_tecnico'] !== '' ? (string)$_POST['lat_tecnico'] : null;
$lngTecnico = isset($_POST['lng_tecnico']) && $_POST['lng_tecnico'] !== '' ? (string)$_POST['lng_tecnico'] : null;
$firmaTecnico = trim((string)($_POST['firma_tecnico'] ?? ''));
$firmaCliente = trim((string)($_POST['firma_cliente'] ?? ''));
$nombreTecnico = trim((string)($_POST['nombre_tecnico'] ?? ''));
$nombreCliente = trim((string)($_POST['nombre_cliente'] ?? ''));
$tecnicosTrabajaron = isset($_POST['tecnicos_trabajaron']) && is_array($_POST['tecnicos_trabajaron']) ? array_map('intval', $_POST['tecnicos_trabajaron']) : [];
$observaciones = trim((string)($_POST['observaciones'] ?? ''));

if ($empresaId <= 0 || $fechaTrabajo === '' || $direccion === '' || $codigoTrabajo === '') {
  header('Location: ../ordenes_trabajo.php?tab=ingresar&error=1');
  exit;
}

try {
  $db->beginTransaction();

  // Siguiente número de orden (simple)
  $stmt = $db->query('SELECT MAX(numero_orden) FROM ordenes_trabajo');
  $ultimoNumero = (int)($stmt->fetchColumn() ?? 0);
  if ($ultimoNumero < 999) { $ultimoNumero = 999; }
  $nuevoNumero = $ultimoNumero + 1;

  // Insert OT
  $stmt = $db->prepare('INSERT INTO ordenes_trabajo (numero_orden, empresa_id, fecha_trabajo, direccion_implementacion, estado, codigo_trabajo, requerimiento_id, contacto, telefono, lat_tecnico, lng_tecnico, firma_tecnico, firma_cliente, nombre_tecnico, nombre_cliente, observaciones, creado_por, creado_en) VALUES (:no,:emp,:ft,:dir,:est,:ct,:req,:cont,:tel,:lat,:lng,:firma_tec,:firma_cli,:nt,:nc,:obs,:cp,NOW())');
  $stmt->execute([
    ':no'=>$nuevoNumero,
    ':emp'=>$empresaId,
    ':ft'=>$fechaTrabajo,
    ':dir'=>$direccion,
    ':est'=>in_array($estado, ['pendiente','en_proceso','completada'], true) ? $estado : 'pendiente',
    ':ct'=>in_array($codigoTrabajo, ['TP','TN','TI'], true) ? $codigoTrabajo : 'TP',
    ':req'=>$requerimientoId,
    ':cont'=>$contacto,
    ':tel'=>$telefono,
    ':lat'=>$latTecnico,
    ':lng'=>$lngTecnico,
    ':firma_tec'=>$firmaTecnico,
    ':firma_cli'=>$firmaCliente,
    ':nt'=>$nombreTecnico,
    ':nc'=>$nombreCliente,
    ':obs'=>$observaciones,
    ':cp'=>(int)$_SESSION['user_id']
  ]);
  $ordenId = (int)$db->lastInsertId();

  // Técnicos trabajaron
  if (!empty($tecnicosTrabajaron)) {
    $insT = $db->prepare('INSERT INTO orden_trabajo_tecnicos (orden_trabajo_id, tecnico_id) VALUES (:ot, :tid)');
    foreach ($tecnicosTrabajaron as $tecnicoId) { if ($tecnicoId > 0) { $insT->execute([':ot'=>$ordenId, ':tid'=>$tecnicoId]); } }
  }

  // Imágenes base64
  $uploadBase = __DIR__ . '/../assets/uploads';
  $imgDir = $uploadBase . '/ordenes_trabajo';
  if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
  $insI = $db->prepare('INSERT INTO orden_trabajo_imagenes (orden_trabajo_id, ruta, nombre_original) VALUES (:ot,:r,:n)');
  $rawImgs = (string)($_POST['imagenes_base64'] ?? '');
  if ($rawImgs !== '') {
    $imgs = json_decode($rawImgs, true);
    if (is_array($imgs)) {
      $idx = 0;
      foreach ($imgs as $dataUrl) {
        if (!is_string($dataUrl) || $dataUrl === '') continue;
        $ext = 'png'; $b64 = $dataUrl;
        if (preg_match('#^data:(image\/(png|jpeg|jpg|webp));base64,(.+)$#i', $dataUrl, $m)) { $ext = strtolower($m[2]); if ($ext==='jpeg') $ext='jpg'; $b64 = $m[3]; }
        $bin = base64_decode($b64, true); if ($bin === false) continue;
        $destName = 'ot_' . $ordenId . '_' . time() . '_' . $idx . '.' . $ext;
        $destAbs = $imgDir . '/' . $destName;
        if (@file_put_contents($destAbs, $bin) !== false) { $rel = 'assets/uploads/ordenes_trabajo/' . $destName; $insI->execute([':ot'=>$ordenId, ':r'=>$rel, ':n'=>$destName]); }
        $idx++;
      }
    }
  }

  // Si se crea como completada y con requerimiento, actualizar requerimiento
  if ($estado === 'completada' && $requerimientoId > 0) {
    try { $stmtReq = $db->prepare('UPDATE requerimientos SET estado = "completado" WHERE id = :req_id'); $stmtReq->execute([':req_id'=>$requerimientoId]); } catch (Throwable $e) {}
  }

  $db->commit();
  header('Location: ../ordenes_trabajo.php?tab=detalle&id=' . $ordenId . '&created=1');
  exit;
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  header('Location: ../ordenes_trabajo.php?tab=ingresar&error=1');
  exit;
}
?>

