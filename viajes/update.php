<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: ../login.php'); exit; }

require_once __DIR__ . '/../config/database.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (($_POST['__action'] ?? '') !== 'update_viaje')) {
  header('Location: ../viajes.php?tab=ver');
  exit;
}

try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  die('Error de conexión.');
}

$viaje_id = (int)($_POST['id'] ?? 0);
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
$kilometraje_final = isset($_POST['kilometraje_final']) && $_POST['kilometraje_final'] !== '' ? (int)$_POST['kilometraje_final'] : null;

$errors = [];
if ($vehiculo === '' && $vehiculo_custom === '') { $errors[] = 'Debe seleccionar o especificar un vehículo.'; }
if ($kilometraje_inicial <= 0) { $errors[] = 'El kilometraje inicial es obligatorio.'; }
if ($combustible === '') { $errors[] = 'Debe seleccionar el nivel de combustible.'; }
if ($neumaticos === '' || $luces === '' || $frenos === '' || $pintura === '' || $documentos === '') { 
  $errors[] = 'Debe completar todo el checklist de seguridad.'; 
}
if ($kilometraje_final !== null && $kilometraje_final <= $kilometraje_inicial) {
  $errors[] = 'El kilometraje final debe ser mayor al inicial.';
}

if (!empty($errors)) {
  header('Location: ../viajes.php?tab=editar&id=' . $viaje_id . '&error=1');
  exit;
}

try {
  $vehiculo_final = ($vehiculo !== '' && $vehiculo !== '__custom__') ? $vehiculo : $vehiculo_custom;
  
  $sets = 'vehiculo=:v, kilometraje_inicial=:ki, combustible=:c, neumaticos=:n, luces=:l, frenos=:f, pintura=:p, documentos=:d, notas_danos=:nd, observacion_general=:og';
  if ($kilometraje_final !== null) { $sets .= ', kilometraje_final=:kf, estado="completado", completado_en=NOW()'; }
  $sql = 'UPDATE viajes SET ' . $sets . ' WHERE id=:id';
  $params = [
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
    ':id' => $viaje_id
  ];
  if ($kilometraje_final !== null) { $params[':kf'] = $kilometraje_final; }
  $stmt = $db->prepare($sql);
  $stmt->execute($params);
  
  // Manejar eliminación de imágenes existentes (archivo + registro en BD)
  $imagenesEliminadas = (string)($_POST['imagenes_eliminadas'] ?? '');
  if ($imagenesEliminadas !== '') {
    $imgsEliminadas = json_decode($imagenesEliminadas, true);
    if (is_array($imgsEliminadas)) {
      foreach ($imgsEliminadas as $imgPath) {
        $fullPath = __DIR__ . '/../' . $imgPath;
        if (file_exists($fullPath)) {
          @unlink($fullPath);
        }
        try {
          $stmtDel = $db->prepare('DELETE FROM viaje_imagenes WHERE viaje_id = :vid AND ruta = :ruta');
          $stmtDel->execute([':vid' => $viaje_id, ':ruta' => (string)$imgPath]);
        } catch (Throwable $e) { /* ignore delete errors */ }
      }
    }
  }

  // Manejo de archivos
  $uploadBase = __DIR__ . '/../assets/uploads';
  $imgDir = $uploadBase . '/viajes';
  if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }

  // Procesar imágenes en base64 y registrar en BD
  $rawImgs = (string)($_POST['imagenes_base64'] ?? '');
  if ($rawImgs !== '') {
    $imgs = json_decode($rawImgs, true);
    if (is_array($imgs)) {
      $idx = 0;
      foreach ($imgs as $dataUrl) {
        if (!is_string($dataUrl) || $dataUrl === '') continue;
        // data:<mime>;base64,<data>
        if (preg_match('#^data:(image\/(png|jpeg|jpg|webp));base64,(.+)$#i', $dataUrl, $m)) {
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
        $destName = 'viaje_' . $viaje_id . '_' . time() . '_' . $idx . '.' . $ext;
        $destAbs = $imgDir . '/' . $destName;
        if (@file_put_contents($destAbs, $bin) !== false) {
          // Registrar en BD
          try {
            $rutaRelativa = 'assets/uploads/viajes/' . $destName;
            $stmtImg = $db->prepare('INSERT INTO viaje_imagenes (viaje_id, ruta, nombre_original, creado_en) VALUES (:vid, :ruta, :nombre, NOW())');
            $stmtImg->execute([
              ':vid' => $viaje_id,
              ':ruta' => $rutaRelativa,
              ':nombre' => $destName
            ]);
          } catch (Throwable $e) { /* ignore insert errors */ }
        }
        $idx++;
      }
    }
  }
  
  // Subida tradicional por archivos solo si no vienen en base64, registrando en BD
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
      $destName = 'viaje_' . $viaje_id . '_' . time() . '_' . $i;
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
              try {
                $rutaRelativa = 'assets/uploads/viajes/' . $destName;
                $stmtImg = $db->prepare('INSERT INTO viaje_imagenes (viaje_id, ruta, nombre_original, creado_en) VALUES (:vid, :ruta, :nombre, NOW())');
                $stmtImg->execute([
                  ':vid' => $viaje_id,
                  ':ruta' => $rutaRelativa,
                  ':nombre' => $destName
                ]);
              } catch (Throwable $e) { /* ignore insert errors */ }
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
          $destName = 'viaje_' . $viaje_id . '_' . time() . '_' . $i . '.' . $saveExt;
          $destAbs = $imgDir . '/' . $destName;
          if (move_uploaded_file($tmp, $destAbs)) {
            // Insertar registro en la tabla viaje_imagenes
            try {
              $rutaRelativa = 'assets/uploads/viajes/' . $destName;
              $stmtImg = $db->prepare('INSERT INTO viaje_imagenes (viaje_id, ruta, nombre_original, creado_en) VALUES (:vid, :ruta, :nombre, NOW())');
              $stmtImg->execute([
                ':vid' => $viaje_id,
                ':ruta' => $rutaRelativa,
                ':nombre' => $destName
              ]);
            } catch (Throwable $e) { /* ignore insert errors */ }
            $processed++;
            error_log("Viajes: Archivo procesado exitosamente: $destName");
          }
        }
      }
    }
  }
  
  header('Location: ../viajes.php?tab=detalle&id=' . $viaje_id . '&updated=1');
  exit;
} catch (Throwable $e) {
  error_log('Error actualizando viaje: ' . $e->getMessage());
  header('Location: ../viajes.php?tab=editar&id=' . $viaje_id . '&error=1');
  exit;
}
?>

