<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'create_requerimiento')) {
  header('Location: ../requerimientos.php?tab=ingresar');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  die('Error de conexión.');
}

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

$errors = [];
if ($empresaId <= 0) { $errors[] = 'empresa'; }
if ($titulo === '') { $errors[] = 'titulo'; }
if ($descripcion === '') { $errors[] = 'descripcion'; }
if ($fechaEstimada === '') { $errors[] = 'fecha_estimada'; }
if ($fechaLimite === '') { $errors[] = 'fecha_limite'; }
if ($lat === null || $lng === null) { $errors[] = 'ubicacion'; }
if (empty($responsables)) { $errors[] = 'responsables'; }

if (!empty($errors)) {
  header('Location: ../requerimientos.php?tab=ingresar&error=1');
  exit;
}

try {
  $db->beginTransaction();

  $stmt = $db->prepare('INSERT INTO requerimientos (empresa_id, titulo, prioridad, descripcion, lat, lng, estado, fecha_ingreso, fecha_estimada, fecha_limite, creado_por, creado_en) VALUES (:emp,:ti,:pri,:des,:lat,:lng,:est,NOW(),:fe,:fl,:cp,NOW())');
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
    ':cp'=>(int)$_SESSION['user_id']
  ]);
  $reqId = (int)$db->lastInsertId();

  if (!empty($responsables)) {
    $insR = $db->prepare('INSERT IGNORE INTO requerimiento_responsables (requerimiento_id, usuario_id) VALUES (:r,:u)');
    foreach ($responsables as $uid) { if ($uid > 0) { $insR->execute([':r'=>$reqId, ':u'=>$uid]); } }
  }

  $uploadBase = __DIR__ . '/../assets/uploads';
  $imgDir = $uploadBase . '/imagenes';
  $docDir = $uploadBase . '/documentos';
  if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
  if (!is_dir($docDir)) { @mkdir($docDir, 0755, true); }
  $insA = $db->prepare('INSERT INTO requerimiento_adjuntos (requerimiento_id, tipo, ruta, nombre_original) VALUES (:r,:t,:p,:n)');

  // Imágenes base64 (si vienen)
  $rawImgs = (string)($_POST['imagenes_base64'] ?? '');
  if ($rawImgs !== '') {
    $imgs = json_decode($rawImgs, true);
    if (is_array($imgs)) {
      $idx = 0;
      foreach ($imgs as $dataUrl) {
        if (!is_string($dataUrl) || $dataUrl === '') continue;
        if (preg_match('#^data:(image\/([a-z0-9.+-]+));base64,(.+)$#i', $dataUrl, $m)) {
          $ext = strtolower($m[2]);
          if ($ext === 'jpeg') $ext = 'jpg';
          $b64 = $m[3];
        } else {
          $ext = 'png';
          $b64 = $dataUrl;
        }
        $allowedImg = ['jpg','jpeg','png','webp','gif','heic','heif'];
        if (!in_array($ext, $allowedImg, true)) { $idx++; continue; }
        $bin = base64_decode($b64, true);
        if ($bin === false) continue;
        $saveExt = $ext;
        $saveBin = $bin;
        if (in_array($ext, ['heic','heif'], true) && class_exists('Imagick')) {
          try {
            $imagick = new Imagick();
            if ($imagick->readImageBlob($bin)) {
              $imagick->setImageFormat('jpg');
              $imagick->setImageCompressionQuality(85);
              $saveBin = $imagick->getImageBlob();
              $saveExt = 'jpg';
            }
            $imagick->clear();
            $imagick->destroy();
          } catch (Throwable $e) {
            $saveExt = $ext;
            $saveBin = $bin;
          }
        }
        $destName = 'img_' . $reqId . '_' . time() . '_' . $idx . '.' . $saveExt;
        $destAbs = $imgDir . '/' . $destName;
        if (@file_put_contents($destAbs, $saveBin) !== false) {
          $rel = 'assets/uploads/imagenes/' . $destName;
          $insA->execute([':r'=>$reqId, ':t'=>'imagen', ':p'=>$rel, ':n'=>$destName]);
        }
        $idx++;
      }
    }
  }

  // Imágenes vía input files (máx 5) si no vino base64
  if ($rawImgs === '' && !empty($_FILES['imagenes']['name']) && is_array($_FILES['imagenes']['name'])) {
    $allowedImg = ['jpg','jpeg','png','webp','gif','heic','heif'];
    $processed = 0;
    for ($i=0; $i<count($_FILES['imagenes']['name']); $i++) {
      if (!is_uploaded_file($_FILES['imagenes']['tmp_name'][$i] ?? '')) continue;
      $orig = (string)$_FILES['imagenes']['name'][$i];
      $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
      if (!in_array($ext, $allowedImg, true)) continue;
      $tmp = $_FILES['imagenes']['tmp_name'][$i];
      $saveExt = $ext;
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
  header('Location: ../requerimientos.php?tab=detalle&id=' . $reqId . '&created=1');
  exit;
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  header('Location: ../requerimientos.php?tab=ingresar&error=1');
  exit;
}
?>

