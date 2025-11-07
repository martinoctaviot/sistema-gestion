<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'update_requerimiento')) {
  header('Location: ../requerimientos.php?tab=ver');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  die('Error de conexión.');
}

$reqId = (int)($_POST['id'] ?? 0);
$empresaId = (int)($_POST['empresa_id'] ?? 0);
$titulo = trim((string)($_POST['titulo'] ?? ''));
$prioridad = (string)($_POST['prioridad'] ?? 'media');
$descripcion = trim((string)($_POST['descripcion'] ?? ''));
$estado = (string)($_POST['estado'] ?? 'pendiente');
$fechaEstimada = (string)($_POST['fecha_estimada'] ?? '');
$fechaLimite = (string)($_POST['fecha_limite'] ?? '');
$lat = (isset($_POST['lat']) && $_POST['lat'] !== '') ? (string)$_POST['lat'] : null;
$lng = (isset($_POST['lng']) && $_POST['lng'] !== '') ? (string)$_POST['lng'] : null;
$responsables = isset($_POST['responsables']) && is_array($_POST['responsables']) ? array_map('intval', $_POST['responsables']) : [];
$imagenesEliminar = trim((string)($_POST['imagenes_eliminar'] ?? ''));
$documentosEliminar = trim((string)($_POST['documentos_eliminar'] ?? ''));

$errors = [];
if ($reqId <= 0) { $errors[] = 'id'; }
if ($empresaId <= 0) { $errors[] = 'empresa'; }
if ($titulo === '') { $errors[] = 'titulo'; }
if ($descripcion === '') { $errors[] = 'descripcion'; }
if ($fechaEstimada === '') { $errors[] = 'fecha_estimada'; }
if ($fechaLimite === '') { $errors[] = 'fecha_limite'; }
if ($lat === null || $lng === null) { $errors[] = 'ubicacion'; }
if (empty($responsables)) { $errors[] = 'responsables'; }

if (!empty($errors)) {
  header('Location: ../requerimientos.php?tab=editar&id=' . max(0, $reqId) . '&error=1');
  exit;
}

try {
  $db->beginTransaction();

  $stmt = $db->prepare('UPDATE requerimientos SET empresa_id=:emp, titulo=:ti, prioridad=:pri, descripcion=:des, lat=:lat, lng=:lng, estado=:est, fecha_estimada=:fe, fecha_limite=:fl WHERE id=:id');
  $stmt->execute([
    ':emp'=>$empresaId,
    ':ti'=>$titulo,
    ':pri'=>in_array($prioridad, ['alta','media','baja'], true) ? $prioridad : 'media',
    ':des'=>$descripcion,
    ':lat'=>$lat,
    ':lng'=>$lng,
    ':est'=>in_array($estado, ['pendiente','en_proceso','completado'], true) ? $estado : 'pendiente',
    ':fe'=>$fechaEstimada !== '' ? $fechaEstimada : null,
    ':fl'=>$fechaLimite !== '' ? $fechaLimite : null,
    ':id'=>$reqId,
  ]);

  // Responsables: reset
  $db->prepare('DELETE FROM requerimiento_responsables WHERE requerimiento_id = :r')->execute([':r'=>$reqId]);
  if (!empty($responsables)) {
    $insR = $db->prepare('INSERT IGNORE INTO requerimiento_responsables (requerimiento_id, usuario_id) VALUES (:r,:u)');
    foreach ($responsables as $uid) { if ($uid > 0) { $insR->execute([':r'=>$reqId, ':u'=>$uid]); } }
  }

  $uploadBase = __DIR__ . '/../assets/uploads';
  $imgDir = $uploadBase . '/imagenes';
  $docDir = $uploadBase . '/documentos';
  if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
  if (!is_dir($docDir)) { @mkdir($docDir, 0755, true); }

  // Eliminar marcados
  if ($imagenesEliminar !== '') {
    $rutas = array_values(array_filter(array_map('trim', explode(',', $imagenesEliminar))));
    foreach ($rutas as $ruta) {
      if ($ruta === '') continue;
      $db->prepare('DELETE FROM requerimiento_adjuntos WHERE requerimiento_id = :r AND tipo = "imagen" AND ruta = :p')->execute([':r'=>$reqId, ':p'=>$ruta]);
      $abs = __DIR__ . '/../' . ltrim($ruta, '/');
      if (is_file($abs)) { @unlink($abs); }
    }
  }
  if ($documentosEliminar !== '') {
    $rutas = array_values(array_filter(array_map('trim', explode(',', $documentosEliminar))));
    foreach ($rutas as $ruta) {
      if ($ruta === '') continue;
      $db->prepare('DELETE FROM requerimiento_adjuntos WHERE requerimiento_id = :r AND tipo = "documento" AND ruta = :p')->execute([':r'=>$reqId, ':p'=>$ruta]);
      $abs = __DIR__ . '/../' . ltrim($ruta, '/');
      if (is_file($abs)) { @unlink($abs); }
    }
  }

  $insA = $db->prepare('INSERT INTO requerimiento_adjuntos (requerimiento_id, tipo, ruta, nombre_original) VALUES (:r,:t,:p,:n)');

  // Nuevas imágenes base64
  $rawImgs = (string)($_POST['imagenes_base64'] ?? '');
  if ($rawImgs !== '') {
    $imgs = json_decode($rawImgs, true);
    if (is_array($imgs)) {
      $processed = 0;
      foreach ($imgs as $i => $dataUrl) {
        if (!is_string($dataUrl) || $dataUrl === '') continue;
        $ext = 'png'; $b64 = $dataUrl;
        if (preg_match('#^data:(image\/(png|jpeg|jpg|webp));base64,(.+)$#i', $dataUrl, $m)) {
          $ext = strtolower($m[2]); if ($ext === 'jpeg') $ext = 'jpg';
          $b64 = $m[3];
        }
        $bin = base64_decode($b64, true);
        if ($bin === false) continue;
        $destName = 'img_' . $reqId . '_' . time() . '_' . $i . '.' . $ext;
        if (@file_put_contents($imgDir . '/' . $destName, $bin) !== false) {
          $rel = 'assets/uploads/imagenes/' . $destName;
          $insA->execute([':r'=>$reqId, ':t'=>'imagen', ':p'=>$rel, ':n'=>'upload.' . $ext]);
          $processed++;
        }
        if ($processed >= 5) break;
      }
    }
  }

  // Nuevas imágenes vía input files
  if ($rawImgs === '' && !empty($_FILES['imagenes']['name']) && is_array($_FILES['imagenes']['name'])) {
    $allowedImg = ['jpg','jpeg','png','webp','heic','heif'];
    $processed = 0;
    for ($i=0; $i<count($_FILES['imagenes']['name']); $i++) {
      if (!is_uploaded_file($_FILES['imagenes']['tmp_name'][$i] ?? '')) continue;
      $orig = (string)$_FILES['imagenes']['name'][$i];
      $tmp = (string)$_FILES['imagenes']['tmp_name'][$i];
      $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
      if (!in_array($ext, $allowedImg, true)) continue;
      $saveExt = in_array($ext, ['jpg','jpeg','png','webp'], true) ? ($ext === 'jpeg' ? 'jpg' : $ext) : 'jpg';
      $destName = 'img_' . $reqId . '_' . time() . '_' . $i;
      $destAbs = '';
      if (in_array($ext, ['heic','heif'], true) && class_exists('Imagick')) {
        try {
          $imagick = new Imagick();
          if ($imagick->readImage($tmp)) {
            $imagick->setImageFormat('jpg');
            $imagick->setImageCompressionQuality(85);
            $destName .= '.jpg';
            $destAbs = $imgDir . '/' . $destName;
            if (@file_put_contents($destAbs, $imagick->getImageBlob()) !== false) {
              $rel = 'assets/uploads/imagenes/' . $destName;
              $insA->execute([':r'=>$reqId, ':t'=>'imagen', ':p'=>$rel, ':n'=>$orig]);
              $processed++;
            }
          }
          $imagick->clear();
          $imagick->destroy();
        } catch (Throwable $e) { $saveExt = $ext; }
      }
      if ($processed < 5) {
        if (!$destAbs) {
          $destName = 'img_' . $reqId . '_' . time() . '_' . $i . '.' . $saveExt;
          $destAbs = $imgDir . '/' . $destName;
          if (move_uploaded_file($tmp, $destAbs)) {
            $rel = 'assets/uploads/imagenes/' . $destName;
            $insA->execute([':r'=>$reqId, ':t'=>'imagen', ':p'=>$rel, ':n'=>$orig]);
            $processed++;
          }
        }
        if ($processed >= 5) break;
      }
    }
  }

  // Documentos
  if (!empty($_FILES['documentos']['name']) && is_array($_FILES['documentos']['name'])) {
    $allowedDoc = ['pdf','doc','docx','xls','xlsx','ppt','pptx','txt','csv'];
    for ($i=0; $i<count($_FILES['documentos']['name']); $i++) {
      if (!is_uploaded_file($_FILES['documentos']['tmp_name'][$i] ?? '')) continue;
      $orig = (string)$_FILES['documentos']['name'][$i];
      $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
      if (!in_array($ext, $allowedDoc, true)) continue;
      $destName = 'doc_' . $reqId . '_' . time() . '_' . $i . '.' . $ext;
      $destAbs = $docDir . '/' . $destName;
      if (move_uploaded_file($_FILES['documentos']['tmp_name'][$i], $destAbs)) {
        $rel = 'assets/uploads/documentos/' . $destName;
        $insA->execute([':r'=>$reqId, ':t'=>'documento', ':p'=>$rel, ':n'=>$orig]);
      }
    }
  }

  $db->commit();
  header('Location: ../requerimientos.php?tab=detalle&id=' . $reqId . '&updated=1');
  exit;
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  header('Location: ../requerimientos.php?tab=editar&id=' . max(0,$reqId) . '&error=1');
  exit;
}
?>

