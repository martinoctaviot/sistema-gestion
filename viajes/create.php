<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'create_viaje')) {
  header('Location: ../viajes.php?tab=ver');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  die('Error de conexión.');
}

$vehiculo = trim((string)($_POST['vehiculo'] ?? ''));
$vehiculo_custom = trim((string)($_POST['vehiculo_custom'] ?? ''));
$kilometraje_inicial = (int)($_POST['kilometraje_inicial'] ?? 0);
$combustible = (string)($_POST['combustible'] ?? '');
$neumaticos = (string)($_POST['neumaticos'] ?? '');
$luces = (string)($_POST['luces'] ?? '');
$frenos = (string)($_POST['frenos'] ?? '');
$pintura = (string)($_POST['pintura'] ?? '');
$documentos = (string)($_POST['documentos'] ?? '');
$notas_danos = trim((string)($_POST['notas_danos'] ?? ''));
$observacion_general = trim((string)($_POST['observacion_general'] ?? ''));

$isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');

$errors = [];
if ($vehiculo === '' && $vehiculo_custom === '') { $errors[] = 'Debe seleccionar o especificar un vehículo.'; }
if ($kilometraje_inicial <= 0) { $errors[] = 'El kilometraje inicial es obligatorio.'; }
if ($combustible === '') { $errors[] = 'Debe seleccionar el nivel de combustible.'; }
if ($neumaticos === '' || $luces === '' || $frenos === '' || $pintura === '' || $documentos === '') { 
  $errors[] = 'Debe completar todo el checklist de seguridad.'; 
}

if (!empty($errors)) {
  $msg = 'Completa todos los campos obligatorios: ' . implode(', ', $errors) . '.';
  error_log("Viajes CREATE: Errores de validación: " . $msg);
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
  }
  header('Location: ../viajes.php?tab=ver&error=1');
  exit;
}

try {
  $db->beginTransaction();
  
  $vehiculo_final = ($vehiculo !== '' && $vehiculo !== '__custom__') ? $vehiculo : $vehiculo_custom;
  
  $stmt = $db->prepare('INSERT INTO viajes (vehiculo, kilometraje_inicial, combustible, neumaticos, luces, frenos, pintura, documentos, notas_danos, observacion_general, estado, creado_por, creado_en) VALUES (:v, :ki, :c, :n, :l, :f, :p, :d, :nd, :og, "activo", :cp, NOW())');
  $stmt->execute([
    ':v' => $vehiculo_final,
    ':ki' => $kilometraje_inicial,
    ':c' => $combustible,
    ':n' => $neumaticos,
    ':l' => $luces,
    ':f' => $frenos,
    ':p' => $pintura,
    ':d' => $documentos,
    ':nd' => $notas_danos,
    ':og' => $observacion_general,
    ':cp' => (int)$_SESSION['user_id']
  ]);
  
  $created_id = (int)$db->lastInsertId();

  // Manejo de archivos
  $uploadBase = __DIR__ . '/../assets/uploads';  
  $imgDir = $uploadBase . '/viajes';
  if (!is_dir($imgDir)) { 
    $mkdirResult = @mkdir($imgDir, 0755, true);
    error_log("Viajes: Intentando crear directorio $imgDir - Resultado: " . ($mkdirResult ? 'OK' : 'FALLO'));
  }
  
  // Procesar imágenes en base64
  $rawImgs = (string)($_POST['imagenes_base64'] ?? '');
  if ($rawImgs !== '') {
    $imgs = json_decode($rawImgs, true);
    if (is_array($imgs)) {
      $idx = 0;
      foreach ($imgs as $dataUrl) {
        if (!is_string($dataUrl) || $dataUrl === '') continue;
        // data:<mime>;base64,<data>
        if (preg_match('#^data:(image/(png|jpeg|jpg|webp));base64,(.+)$#i', $dataUrl, $m)) {
          $ext = strtolower($m[2]);
          if ($ext === 'jpeg') $ext = 'jpg';
          $b64 = $m[3];
        } else {
          // asumir png si no viene prefijo
          $ext = 'png';
          $b64 = $dataUrl;
        }
        $bin = base64_decode($b64, true);
        if ($bin === false) continue;
        $destName = 'viaje_' . $created_id . '_' . time() . '_' . $idx . '.' . $ext;
        $destAbs = $imgDir . '/' . $destName;
        if (@file_put_contents($destAbs, $bin) !== false) {
          // Insertar registro en la tabla viaje_imagenes
          $rel = 'assets/uploads/viajes/' . $destName;
          $stmtImg = $db->prepare('INSERT INTO viaje_imagenes (viaje_id, ruta, nombre_original, creado_en) VALUES (:vid, :ruta, :nombre, NOW())');
          $stmtImg->execute([
            ':vid' => $created_id,
            ':ruta' => $rel,
            ':nombre' => $destName
          ]);
          error_log("Viajes: Imagen guardada y registrada en BD: " . $destName);
        }
        $idx++;
      }
    }
  }
  
  // Subida tradicional por archivos (máximo 5) solo si no vienen en base64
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
      $destName = 'viaje_' . $created_id . '_' . time() . '_' . $i;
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
              // Insertar registro en la tabla viaje_imagenes
              $rutaRelativa = 'assets/uploads/viajes/' . $destName;
              $stmtImg = $db->prepare('INSERT INTO viaje_imagenes (viaje_id, ruta, nombre_original, creado_en) VALUES (:vid, :ruta, :nombre, NOW())');
              $stmtImg->execute([
                ':vid' => $created_id,
                ':ruta' => $rutaRelativa,
                ':nombre' => $destName
              ]);
              $processed++;
              error_log("Viajes: Archivo procesado exitosamente: $destName");
            }
          }
          $imagick->clear();
          $imagick->destroy();
        } catch (Throwable $e) {
          // Fallback: guardar HEIC/HEIF tal cual
          $saveExt = $ext;
        }
      }
      if ($processed < 5) {
        if (!$destAbs) { // no se convirtió
          $destName = 'viaje_' . $created_id . '_' . time() . '_' . $i . '.' . $saveExt;
          $destAbs = $imgDir . '/' . $destName;
          if (move_uploaded_file($tmp, $destAbs)) {
            // Insertar registro en la tabla viaje_imagenes
            $rutaRelativa = 'assets/uploads/viajes/' . $destName;
            $stmtImg = $db->prepare('INSERT INTO viaje_imagenes (viaje_id, ruta, nombre_original, creado_en) VALUES (:vid, :ruta, :nombre, NOW())');
            $stmtImg->execute([
              ':vid' => $created_id,
              ':ruta' => $rutaRelativa,
              ':nombre' => $destName
            ]);
            $processed++;
            error_log("Viajes: Archivo procesado exitosamente: $destName");
          }
        }
      }
    }
  }

  $db->commit();
  error_log("Viajes CREATE: Viaje creado exitosamente con ID: $created_id");
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'id' => $created_id]);
    exit;
  } else {
    header('Location: ../viajes.php?tab=detalle&id=' . $created_id . '&created=1');
    exit;
  }
} catch (Throwable $e) {
  if ($db->inTransaction()) { $db->rollBack(); }
  error_log("Viajes CREATE ERROR: " . $e->getMessage());
  error_log("Viajes CREATE ERROR: " . $e->getTraceAsString());
  $msg = 'Error al guardar el viaje: ' . $e->getMessage() . '. Revisa los logs del servidor.';
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'msg' => $msg]);
    exit;
  }
  header('Location: ../viajes.php?tab=ver&error=1');
  exit;
}
?>

