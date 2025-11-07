<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'update_orden_trabajo')) {
  header('Location: ../ordenes_trabajo.php?tab=ver');
  exit;
}

try { $db = (new Database())->getConnection(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) { die('Error de conexión.'); }

$ordenId = (int)($_POST['id'] ?? 0);
$empresaId = (int)($_POST['empresa_id'] ?? 0);
$fechaTrabajo = trim((string)($_POST['fecha_trabajo'] ?? ''));
$direccion = trim((string)($_POST['direccion_implementacion'] ?? ''));
$estado = trim((string)($_POST['estado'] ?? ''));
$codigoTrabajo = trim((string)($_POST['codigo_trabajo'] ?? ''));
$requerimientoId = (int)($_POST['requerimiento_id'] ?? 0);
$contacto = trim((string)($_POST['contacto'] ?? ''));
$telefono = trim((string)($_POST['telefono'] ?? ''));
$observaciones = trim((string)($_POST['observaciones'] ?? ''));
$nombreTecnico = trim((string)($_POST['nombre_tecnico'] ?? ''));
$nombreCliente = trim((string)($_POST['nombre_cliente'] ?? ''));
$firmaTecnico = trim((string)($_POST['firma_tecnico'] ?? ''));
$firmaCliente = trim((string)($_POST['firma_cliente'] ?? ''));
$tecnicosTrabajaron = isset($_POST['tecnicos_trabajaron']) && is_array($_POST['tecnicos_trabajaron']) ? array_map('intval', $_POST['tecnicos_trabajaron']) : [];

if ($ordenId <= 0 || $empresaId <= 0 || $fechaTrabajo === '' || $direccion === '') {
  header('Location: ../ordenes_trabajo.php?tab=editar&id=' . max(0,$ordenId) . '&error=1');
  exit;
}

try {
  $db->beginTransaction();

  $stmt = $db->prepare('UPDATE ordenes_trabajo SET empresa_id=:emp, fecha_trabajo=:fecha, direccion_implementacion=:di, estado=:est, codigo_trabajo=:ct, requerimiento_id=:req, contacto=:con, telefono=:tel, observaciones=:obs, nombre_tecnico=:nt, nombre_cliente=:nc, firma_tecnico=:firma_tec, firma_cliente=:firma_cli WHERE id=:id');
  $stmt->execute([
    ':emp'=>$empresaId,
    ':fecha'=>$fechaTrabajo,
    ':di'=>$direccion,
    ':est'=>$estado,
    ':ct'=>$codigoTrabajo,
    ':req'=>$requerimientoId > 0 ? $requerimientoId : null,
    ':con'=>$contacto,
    ':tel'=>$telefono,
    ':obs'=>$observaciones,
    ':nt'=>$nombreTecnico,
    ':nc'=>$nombreCliente,
    ':firma_tec'=>$firmaTecnico,
    ':firma_cli'=>$firmaCliente,
    ':id'=>$ordenId
  ]);

  // Reset técnicos y volver a insertar
  $db->prepare('DELETE FROM orden_trabajo_tecnicos WHERE orden_trabajo_id = :id')->execute([':id'=>$ordenId]);
  if (!empty($tecnicosTrabajaron)) {
    $insT = $db->prepare('INSERT INTO orden_trabajo_tecnicos (orden_trabajo_id, tecnico_id) VALUES (:ot, :tid)');
    foreach ($tecnicosTrabajaron as $tecnicoId) { if ($tecnicoId > 0) { $insT->execute([':ot'=>$ordenId, ':tid'=>$tecnicoId]); } }
  }

  // Eliminar imágenes marcadas
  $imagenesEliminar = trim((string)($_POST['imagenes_eliminar'] ?? ''));
  if ($imagenesEliminar !== '') {
    $rutasEliminar = array_values(array_filter(array_map('trim', explode(',', $imagenesEliminar))));
    foreach ($rutasEliminar as $ruta) {
      $db->prepare('DELETE FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id AND ruta = :ruta')->execute([':id'=>$ordenId, ':ruta'=>$ruta]);
      $archivoCompleto = __DIR__ . '/../' . ltrim($ruta, '/'); if (is_file($archivoCompleto)) { @unlink($archivoCompleto); }
    }
  }

  // Nuevas imágenes base64
  $uploadBase = __DIR__ . '/../assets/uploads';
  $imgDir = $uploadBase . '/ordenes_trabajo'; if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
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
        if (@file_put_contents($imgDir . '/' . $destName, $bin) !== false) { $rel = 'assets/uploads/ordenes_trabajo/' . $destName; $insI->execute([':ot'=>$ordenId, ':r'=>$rel, ':n'=>'upload.' . $ext]); }
        $idx++;
      }
    }
  }

  // Si se marcó como completada, actualizar requerimiento asociado
  if ($estado === 'completada' && $requerimientoId > 0) {
    try { $db->prepare('UPDATE requerimientos SET estado = "completado" WHERE id = :id')->execute([':id'=>$requerimientoId]); } catch (Throwable $e) {}
  }

  $db->commit();
  header('Location: ../ordenes_trabajo.php?tab=detalle&id=' . $ordenId . '&updated=1');
  exit;
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  header('Location: ../ordenes_trabajo.php?tab=editar&id=' . max(0,$ordenId) . '&error=1');
  exit;
}
?>

