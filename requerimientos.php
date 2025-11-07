<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

require_once __DIR__ . '/config/database.php';

$msg = '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'ver';
$forcedDetailId = null;

// Endpoint AJAX: geocoding proxy (Nominatim)
if (($_GET['__action'] ?? '') === 'geocode') {
  header('Content-Type: application/json; charset=utf-8');
  $q = trim((string)($_GET['q'] ?? ''));
  $limit = (int)($_GET['limit'] ?? 8);
  if ($q === '' || mb_strlen($q) < 3) { echo json_encode([]); exit; }
  $limit = max(1, min(10, $limit));
  $viewbox = '-76,-17,-66,-56'; // Chile bias (left,top,right,bottom)
  $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&addressdetails=1&bounded=1&countrycodes=cl&viewbox=' . rawurlencode($viewbox) . '&limit=' . $limit . '&accept-language=es&q=' . rawurlencode($q);
  try {
    $ch = curl_init();
    curl_setopt_array($ch, [
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_TIMEOUT => 5,
      CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Accept-Language: es',
        'User-Agent: dev-requerimientos/1.0 (+contacto@telnext.cl)'
      ],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { echo json_encode([]); exit; }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) { echo json_encode([]); exit; }
    echo $resp; exit;
  } catch (Throwable $e) {
    echo json_encode([]); exit;
  }
}

// Endpoint AJAX: reverse geocoding (lat,lng -> address)
if (($_GET['__action'] ?? '') === 'reverse') {
  header('Content-Type: application/json; charset=utf-8');
  $lat = (string)($_GET['lat'] ?? '');
  $lng = (string)($_GET['lng'] ?? '');
  if ($lat === '' || $lng === '') { echo json_encode(null); exit; }
  $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&accept-language=es&addressdetails=1&lat=' . rawurlencode($lat) . '&lon=' . rawurlencode($lng);
  try {
    $ch = curl_init();
    curl_setopt_array($ch, [
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_TIMEOUT => 5,
      CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Accept-Language: es',
        'User-Agent: dev-requerimientos/1.0 (+contacto@telnext.cl)'
      ],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { echo json_encode(null); exit; }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) { echo json_encode(null); exit; }
    echo $resp; exit;
  } catch (Throwable $e) {
    echo json_encode(null); exit;
  }
}

// Conexión
try { $db = (new Database())->getConnection(); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) { die('Error de conexión.'); }

// Endpoint AJAX: crear empresa rápida
// Eliminar requerimiento
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['__action'] ?? '') === 'delete_requerimiento')) {
  $reqId = (int)($_POST['id'] ?? 0);
  $ok = false;
  if ($reqId > 0) {
    try {
      $db->beginTransaction();
      // Eliminar adjuntos físicos
      $stA = $db->prepare('SELECT ruta FROM requerimiento_adjuntos WHERE requerimiento_id = :id');
      $stA->execute([':id' => $reqId]);
      $rutas = $stA->fetchAll(PDO::FETCH_COLUMN) ?: [];
      foreach ($rutas as $ruta) {
        $abs = __DIR__ . '/' . ltrim((string)$ruta, '/');
        if (is_file($abs)) { @unlink($abs); }
      }
      // Eliminar adjuntos y responsables
      $db->prepare('DELETE FROM requerimiento_adjuntos WHERE requerimiento_id = :id')->execute([':id' => $reqId]);
      $db->prepare('DELETE FROM requerimiento_responsables WHERE requerimiento_id = :id')->execute([':id' => $reqId]);
      // Eliminar requerimiento
      $db->prepare('DELETE FROM requerimientos WHERE id = :id')->execute([':id' => $reqId]);
      $db->commit();
      $ok = true;
    } catch (Throwable $e) {
      if ($db->inTransaction()) { $db->rollBack(); }
      error_log('Error eliminando requerimiento: ' . $e->getMessage());
    }
  }
  $isAjax = (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (($_POST['__ajax'] ?? '') === '1');
  if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok' => $ok]); exit; }
  if ($ok) { header('Location: requerimientos.php?tab=ver&deleted=1'); exit; }
  $msg = 'No se pudo eliminar el requerimiento.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__action'] ?? '') === 'create_company_json') {
  header('Content-Type: application/json; charset=utf-8');
  $nombre = trim((string)($_POST['nombre'] ?? ''));
  $rut = trim((string)($_POST['rut'] ?? ''));
  $email = trim((string)($_POST['email_contacto'] ?? ''));
  $razon = trim((string)($_POST['razon_social'] ?? ''));
  $giro = trim((string)($_POST['giro'] ?? ''));
  $direccion = trim((string)($_POST['direccion'] ?? ''));
  $telefono = trim((string)($_POST['telefono'] ?? ''));
  $estado = 'activa';
  if ($nombre === '' || $rut === '' || $email === '') { echo json_encode(['ok'=>false,'error'=>'Nombre, RUT y correo son obligatorios.']); exit; }
  try {
    $sql = 'INSERT INTO empresas (nombre, razon_social, rut, giro, direccion, telefono, email_contacto, estado, fecha_creacion) VALUES (:n,:rs,:rut,:g,:d,:t,:e,:es,NOW())';
    $db->prepare($sql)->execute([':n'=>$nombre, ':rs'=>$razon, ':rut'=>$rut, ':g'=>$giro, ':d'=>$direccion, ':t'=>$telefono, ':e'=>$email, ':es'=>$estado]);
    $id = (int)$db->lastInsertId();
    echo json_encode(['ok'=>true,'empresa'=>['id'=>$id,'nombre'=>$nombre,'rut'=>$rut]]); exit;
  } catch (Throwable $e) {
    echo json_encode(['ok'=>false,'error'=>'No se pudo crear la empresa.']); exit;
  }
}

// Crear requerimiento
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__action'] ?? '') === 'create_requerimiento') {
  error_log('Procesando crear requerimiento...');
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
  if ($empresaId <= 0) { $errors[] = 'La empresa es obligatoria.'; }
  if ($titulo === '') { $errors[] = 'El título es obligatorio.'; }
  if ($descripcion === '') { $errors[] = 'La descripción es obligatoria.'; }
  if ($fechaEstimada === '') { $errors[] = 'La fecha estimada es obligatoria.'; }
  if ($fechaLimite === '') { $errors[] = 'La fecha límite es obligatoria.'; }
  if ($lat === null || $lng === null) { $errors[] = 'Debes seleccionar una ubicación en el mapa.'; }
  if (empty($responsables)) { $errors[] = 'Debes asignar al menos un técnico.'; }

  if (!empty($errors)) {
    $msg = 'Completa todos los campos obligatorios (excepto adjuntos).';
    $tab = 'ingresar';
  } else {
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

      // Manejo de archivos
      $uploadBase = __DIR__ . '/assets/uploads';
      $imgDir = $uploadBase . '/imagenes';
      $docDir = $uploadBase . '/documentos';
      if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
      if (!is_dir($docDir)) { @mkdir($docDir, 0755, true); }
      $insA = $db->prepare('INSERT INTO requerimiento_adjuntos (requerimiento_id, tipo, ruta, nombre_original) VALUES (:r,:t,:p,:n)');

      // Soporte para imágenes base64 (misma forma que en órdenes de trabajo)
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
              // asumir png si no viene prefijo
              $ext = 'png';
              $b64 = $dataUrl;
            }
            // Validar contra los mismos tipos permitidos que en la subida tradicional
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
                // Si falla la conversión, se guarda el binario original HEIC/HEIF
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
            } catch (Throwable $e) {
              // Fallback: guardar HEIC/HEIF tal cual
              $saveExt = $ext;
            }
          }
          if ($processed < 5) {
            if (!$destAbs) { // no se convirtió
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
      error_log('Requerimiento creado exitosamente, redirigiendo...');
      // Redirigir al detalle del requerimiento recién creado
      header('Location: requerimientos.php?tab=detalle&id=' . $reqId . '&created=1');
      exit;
    } catch (Throwable $e) {
      if ($db->inTransaction()) { $db->rollBack(); }
      $msg = 'No se pudo crear el requerimiento.';
    }
  }
}



// Actualizar requerimiento
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['__action'] ?? '') === 'update_requerimiento')) {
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
  if ($reqId <= 0) { $errors[] = 'ID inválido.'; }
  if ($empresaId <= 0) { $errors[] = 'La empresa es obligatoria.'; }
  if ($titulo === '') { $errors[] = 'El título es obligatorio.'; }
  if ($descripcion === '') { $errors[] = 'La descripción es obligatoria.'; }
  if ($fechaEstimada === '') { $errors[] = 'La fecha estimada es obligatoria.'; }
  if ($fechaLimite === '') { $errors[] = 'La fecha límite es obligatoria.'; }
  if ($lat === null || $lng === null) { $errors[] = 'Debes seleccionar una ubicación en el mapa.'; }
  if (empty($responsables)) { $errors[] = 'Debes asignar al menos un técnico.'; }

  if (!empty($errors)) {
    $msg = 'Completa todos los campos obligatorios.';
    $tab = 'editar';
    $_GET['id'] = (string)$reqId;
  } else {
    try {
      $db->beginTransaction();

      // Actualizar datos base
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

      // Actualizar responsables: eliminar e insertar
      $db->prepare('DELETE FROM requerimiento_responsables WHERE requerimiento_id = :r')->execute([':r'=>$reqId]);
      if (!empty($responsables)) {
        $insR = $db->prepare('INSERT IGNORE INTO requerimiento_responsables (requerimiento_id, usuario_id) VALUES (:r,:u)');
        foreach ($responsables as $uid) { if ($uid > 0) { $insR->execute([':r'=>$reqId, ':u'=>$uid]); } }
      }

      // Manejo de adjuntos: eliminar marcados
      $uploadBase = __DIR__ . '/assets/uploads';
      $imgDir = $uploadBase . '/imagenes';
      $docDir = $uploadBase . '/documentos';
      if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
      if (!is_dir($docDir)) { @mkdir($docDir, 0755, true); }

      if ($imagenesEliminar !== '') {
        $rutas = array_values(array_filter(array_map('trim', explode(',', $imagenesEliminar))));
        foreach ($rutas as $ruta) {
          if ($ruta === '') continue;
          $db->prepare('DELETE FROM requerimiento_adjuntos WHERE requerimiento_id = :r AND tipo = "imagen" AND ruta = :p')->execute([':r'=>$reqId, ':p'=>$ruta]);
          $abs = __DIR__ . '/' . ltrim($ruta, '/');
          if (is_file($abs)) { @unlink($abs); }
        }
      }
      if ($documentosEliminar !== '') {
        $rutas = array_values(array_filter(array_map('trim', explode(',', $documentosEliminar))));
        foreach ($rutas as $ruta) {
          if ($ruta === '') continue;
          $db->prepare('DELETE FROM requerimiento_adjuntos WHERE requerimiento_id = :r AND tipo = "documento" AND ruta = :p')->execute([':r'=>$reqId, ':p'=>$ruta]);
          $abs = __DIR__ . '/' . ltrim($ruta, '/');
          if (is_file($abs)) { @unlink($abs); }
        }
      }

      $insA = $db->prepare('INSERT INTO requerimiento_adjuntos (requerimiento_id, tipo, ruta, nombre_original) VALUES (:r,:t,:p,:n)');

      // Imágenes nuevas en base64 (misma forma que crear)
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

      // Imágenes por input file (incluye soporte HEIC/HEIF si Imagick está disponible)
      // Evitar duplicados: si llegaron en base64, no procesar también $_FILES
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
      header('Location: requerimientos.php?tab=detalle&id=' . $reqId . '&updated=1');
      exit;
    } catch (Throwable $e) {
      if ($db->inTransaction()) { $db->rollBack(); }
      $msg = 'No se pudo actualizar el requerimiento.';
      $tab = 'editar';
      $_GET['id'] = (string)$reqId;
    }
  }
}

// Datos para selects
$empresas = [];
$usuarios = [];
try {
  $q = $db->query('SELECT id, nombre, rut FROM empresas ORDER BY nombre ASC');
  $empresas = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $empresas = []; }
try {
  $q = $db->query('SELECT id, nombre FROM usuarios ORDER BY nombre ASC');
  $usuarios = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $usuarios = []; }
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Requerimientos</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <style>
      .confirm-overlay { position: fixed; inset: 0; background: rgba(8,12,22,0.6); backdrop-filter: blur(4px); z-index: 9999; }
      #map { height: 320px; border-radius: 12px; overflow: hidden; }
      @media (max-width: 480px) { #map { height: 260px; } }
      
      /* Spinner de carga personalizado */
      #loading-overlay svg {
        width: 3.25em;
        transform-origin: center;
        animation: rotate4 2s linear infinite;
      }
      
      #loading-overlay circle {
        fill: none;
        stroke: hsl(214, 97%, 59%);
        stroke-width: 2;
        stroke-dasharray: 1, 200;
        stroke-dashoffset: 0;
        stroke-linecap: round;
        animation: dash4 1.5s ease-in-out infinite;
      }
      
      @keyframes rotate4 {
        100% {
          transform: rotate(360deg);
        }
      }
      
      @keyframes dash4 {
        0% {
          stroke-dasharray: 1, 200;
          stroke-dashoffset: 0;
        }
        50% {
          stroke-dasharray: 90, 200;
          stroke-dashoffset: -35px;
        }
        100% {
          stroke-dashoffset: -125px;
        }
      }
      
      /* Badge con borde como en órdenes de trabajo */
      .badge { border: 1px solid var(--border); }
      
      /* Badge Pendiente - Estilo sobrio alineado con el sistema */
      .badge-pendiente {
        background-color: var(--accent);
        color: var(--text-muted);
        border: 1px solid var(--border);
        font-weight: 500;
      }
      
      /* Badge En Proceso - Estilo sobrio con tinte sutil */
      .badge-en-proceso {
        background-color: var(--accent);
        color: var(--text);
        border: 1px solid var(--border);
        font-weight: 500;
      }
      
      /* Badge Completado - Estilo sobrio con color primario sutil */
      .badge-completado {
        background-color: var(--primary-bg);
        color: var(--primary);
        border: 1px solid var(--primary);
        font-weight: 500;
      }
      
      /* Mantener compatibilidad con badge-green existente */
      .badge-green {
        background-color: var(--primary-bg);
        color: var(--primary);
        border: 1px solid var(--primary);
      }
      
      /* Estilos para botones de acción - Colores sobrios */
      .btn-action-ver {
        background-color: var(--accent);
        color: var(--text-muted);
        border: 1px solid var(--border);
        font-weight: 500;
        transition: all 0.2s;
      }
      
      .btn-action-ver:hover {
        background-color: var(--card);
        color: var(--text);
        border-color: var(--border);
      }
      
      .btn-action-editar {
        background-color: var(--accent);
        color: var(--text);
        border: 1px solid var(--border);
        font-weight: 500;
        transition: all 0.2s;
      }
      
      .btn-action-editar:hover {
        background-color: var(--primary-bg);
        color: var(--primary);
        border-color: var(--primary);
      }
      
      /* Mejoras visuales generales */
      
      /* Tablas con mejor hover y espaciado */
      table tbody tr {
        transition: background-color 0.15s ease, transform 0.15s ease;
      }
      
      table tbody tr:hover {
        background-color: var(--accent);
        transform: translateX(2px);
      }
      
      /* Mejor separación visual en tablas */
      table thead th {
        border-bottom: 2px solid var(--border);
        padding-bottom: 0.75rem;
        font-weight: 600;
        letter-spacing: 0.025em;
      }
      
      table tbody td {
        padding-top: 0.875rem;
        padding-bottom: 0.875rem;
      }
      
      /* Cards con hover más elegante */
      .deep-ui-card {
        transition: box-shadow 0.2s ease, transform 0.2s ease;
      }
      
      .deep-ui-card:hover {
        box-shadow: 0 6px 24px rgba(0, 0, 0, 0.08);
      }
      
      .dark .deep-ui-card:hover {
        box-shadow: 0 6px 24px rgba(0, 0, 0, 0.3), 0 0 0 1px rgba(255, 255, 255, 0.08);
      }
      
      /* Inputs con mejor focus */
      input:focus, select:focus, textarea:focus {
        outline: none;
        border-color: var(--primary);
        box-shadow: 0 0 0 3px var(--primary-bg);
      }
      
      /* Badges con mejor espaciado */
      .badge {
        padding: 0.375rem 0.75rem;
        font-size: 0.75rem;
        letter-spacing: 0.025em;
        transition: all 0.15s ease;
      }
      
      /* Botones con mejor feedback */
      .deep-ui-button {
        transition: all 0.2s ease;
      }
      
      .deep-ui-button:active {
        transform: scale(0.98);
      }
      
      /* Separadores más sutiles */
      .border-t, .border-b {
        border-color: var(--border);
      }
      
      /* Mejor espaciado en formularios */
      form label {
        margin-bottom: 0.5rem;
        font-weight: 500;
        display: block;
      }
      
      /* Animación suave para elementos que aparecen */
      @keyframes fadeIn {
        from {
          opacity: 0;
          transform: translateY(8px);
        }
        to {
          opacity: 1;
          transform: translateY(0);
        }
      }
      
      .deep-ui-card {
        animation: fadeIn 0.3s ease-out;
      }
      
      /* Mejor contraste en modo oscuro */
      .dark table tbody tr:hover {
        background-color: var(--accent);
      }
      
      /* Espaciado mejorado en grid de imágenes */
      .grid img, .grid a {
        transition: transform 0.2s ease, box-shadow 0.2s ease;
      }
      
      .grid img:hover, .grid a:hover {
        transform: scale(1.02);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
      }
      
      /* Mejora para títulos largos en tablas */
      table td a.truncate {
        display: block;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        cursor: pointer;
      }
      
      /* Tooltip mejorado para títulos */
      [title] {
        position: relative;
      }
      
      /* Asegurar que truncate funcione correctamente */
      .truncate {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
      }
      
      /* Mejorar el ancho de la columna de título - usar clase específica */
      table td.title-cell {
        min-width: 200px;
        max-width: 400px;
      }
      
      @media (min-width: 768px) {
        table td.title-cell {
          max-width: 500px;
        }
      }
      
      /* Estilos de prioridad - Solo color de texto varía, fondo igual */
      .badge-prioridad-alta {
        background-color: var(--accent);
        color: var(--text);
        border: 1px solid var(--border);
        font-weight: 500;
      }
      
      .badge-prioridad-media {
        background-color: var(--accent);
        color: var(--text-muted);
        border: 1px solid var(--border);
        font-weight: 500;
      }
      
      .badge-prioridad-baja {
        background-color: var(--accent);
        color: var(--text-muted);
        border: 1px solid var(--border);
        font-weight: 500;
        opacity: 0.7;
      }
      
      /* Mantener compatibilidad con clases existentes */
      .badge-red {
        background-color: var(--accent);
        color: var(--text);
        border: 1px solid var(--border);
        font-weight: 500;
      }
      
      .badge-gray {
        background-color: var(--accent);
        color: var(--text-muted);
        border: 1px solid var(--border);
      }
      
      /* Botón principal - Nuevo requerimiento/Nueva orden */
      .btn-primary-action {
        background-color: var(--primary-bg);
        color: var(--primary);
        border: 1px solid var(--primary);
        font-weight: 600;
        padding: 0.625rem 1.25rem;
        border-radius: 0.75rem;
        transition: all 0.2s ease;
        box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
      }
      
      .btn-primary-action:hover {
        background-color: var(--primary);
        color: #ffffff;
        border-color: var(--primary);
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(82, 86, 255, 0.25);
      }
      
      .btn-primary-action:active {
        transform: translateY(0);
        box-shadow: 0 2px 4px rgba(82, 86, 255, 0.2);
      }
      
      .dark .btn-primary-action {
        box-shadow: 0 2px 8px rgba(82, 86, 255, 0.15);
      }
      
      .dark .btn-primary-action:hover {
        box-shadow: 0 4px 16px rgba(82, 86, 255, 0.35);
      }
      
      .btn-primary-action svg {
        transition: transform 0.2s ease;
      }
      
      .btn-primary-action:hover svg {
        transform: scale(1.1);
      }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <main class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
      <?php if ($tab !== 'editar'): ?>
      <div class="deep-ui-card p-6 mb-6">
        <div class="flex items-start md:items-center justify-between gap-3 flex-wrap">
          <div class="flex-1 min-w-0">
            <?php
              $pageTitle = 'Requerimientos';
              $pageSub = 'Ingresa y visualiza los requerimientos del sistema.';
              if ($tab === 'ingresar') { $pageTitle = 'Nuevo requerimiento'; $pageSub = 'Completa el formulario para registrar un nuevo requerimiento.'; }
              elseif ($tab === 'detalle') { $pageTitle = 'Detalle de requerimiento'; $pageSub = 'Visualiza la información y archivos del requerimiento.'; }
              elseif ($tab === 'editar') { $pageTitle = 'Editar requerimiento'; $pageSub = 'Actualiza los datos del requerimiento.'; }
            ?>
            <div class="flex items-center gap-3">
              <h1 class="text-2xl font-bold mb-1"><?= $pageTitle ?></h1>
            </div>
            <div class="flex items-center gap-3">
              <p class="text-[var(--text-muted)] flex-1"><?= $pageSub ?></p>
            </div>
          </div>
          <div class="w-full md:w-auto md:ml-auto flex items-center gap-2 mt-3 md:mt-0">
            <?php if ($tab === 'ver'): ?>
              <a href="?tab=ingresar" class="btn-primary-action flex items-center gap-2 w-full md:w-auto justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Nuevo requerimiento
              </a>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($msg): ?>
        <div class="mb-4 p-3 rounded border border-[var(--border)] bg-[var(--card)]"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
        <script>(function(){ try { new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }}).success('<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>'); } catch(_) {} })();</script>
      <?php endif; ?>

      <?php if ($tab === 'ingresar'): ?>
      <section class="deep-ui-card p-6">
        <form id="req-form" action="requerimientos/create.php" method="post" enctype="multipart/form-data" class="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <input type="hidden" name="__action" value="create_requerimiento" />

          <div class="lg:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-sm mb-1">Empresa</label>
              <select id="empresa_id" name="empresa_id" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required>
                <option value="">Seleccione empresa...</option>
                <?php foreach ($empresas as $e): ?>
                  <option value="<?= (int)$e['id'] ?>" data-rut="<?= htmlspecialchars((string)$e['rut'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$e['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
                <option value="__create__">+ Crear empresa...</option>
              </select>
            </div>
            <div>
              <label class="block text-sm mb-1">RUT</label>
              <input id="empresa_rut" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" placeholder="Se autocompleta" readonly />
            </div>
          </div>

          <div class="lg:col-span-2">
            <label class="block text-sm mb-1">Título</label>
            <input name="titulo" placeholder="Escribe un título descriptivo" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
          </div>

          <div>
            <label class="block text-sm mb-1">Prioridad</label>
            <select name="prioridad" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
              <option value="" selected disabled>Seleccione prioridad...</option>
              <option value="alta">Alta</option>
              <option value="media">Media</option>
              <option value="baja">Baja</option>
            </select>
          </div>
          <div>
            <label class="block text-sm mb-1">Estado</label>
            <select name="estado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
              <option value="" selected disabled>Seleccione estado...</option>
              <option value="pendiente">Pendiente</option>
              <option value="en_proceso">En proceso</option>
              <option value="completado">Completado</option>
            </select>
          </div>

          <div class="lg:col-span-2">
            <label class="block text-sm mb-1">Descripción</label>
            <textarea name="descripcion" rows="5" placeholder="Describe el requerimiento con detalles relevantes" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required></textarea>
          </div>

          <div class="lg:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-sm mb-1">Fecha estimada P.M</label>
              <input type="date" name="fecha_estimada" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
            </div>
            <div>
              <label class="block text-sm mb-1">Fecha límite</label>
              <input type="date" name="fecha_limite" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
            </div>
          </div>

          <div class="lg:col-span-2">
            <label class="block text-sm mb-2">Lugar de trabajo</label>
            <div class="flex items-center gap-2 mb-2">
              <div class="flex items-center gap-2 w-full" id="geocode-create-wrap">
                <input type="text" id="geocode-create" placeholder="Buscar dirección o lugar..." class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                <button type="button" id="geocode-create-btn" class="deep-ui-button px-3 py-2 rounded-lg" aria-label="Buscar ubicación">🔍</button>
              </div>
            </div>
            <div id="map-create-wrapper" class="hidden">
            <div id="map" class="bg-[var(--accent)]"></div>
            </div>
            <input type="hidden" id="lat" name="lat" />
            <input type="hidden" id="lng" name="lng" />
            <div class="text-xs text-[var(--text-muted)] mt-1">Busca un lugar o haz click en el mapa y mueve el pin; guardamos la dirección precisa.</div>
          </div>

          <div class="lg:col-span-2">
            <label class="block text-sm mb-1">Técnicos asignados</label>
            <div id="resp-picker-create" class="w-full"></div>
            <select id="select-tecnico" name="responsables[]" multiple class="hidden w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm min-h-[44px]">
            <?php foreach ($usuarios as $u): ?>
              <option value="<?= (int)$u['id'] ?>"><?= htmlspecialchars((string)$u['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
            </select>
            <div class="text-xs text-[var(--text-muted)] mt-1">Usa el selector para agregar técnicos. Usa la X para quitar.</div>
          </div>

          <div>
            <label class="block text-sm mb-2 font-medium">Adjuntar imágenes</label>
            <div class="mb-3 p-3 bg-[var(--accent)] rounded-lg border border-[var(--border)]">
              <div class="flex items-start gap-2">
                <svg class="w-5 h-5 text-[var(--primary)] flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
                <div class="text-xs text-[var(--text)]">
                  <p class="font-medium mb-1">Especificaciones de las imágenes:</p>
                  <ul class="space-y-0.5 text-[var(--text-muted)]">
                    <li>• Máximo: <strong class="text-[var(--text)]">5 imágenes</strong></li>
                    <li>• Tamaño máximo por imagen: <strong class="text-[var(--text)]">10 MB</strong></li>
                    <li>• Formatos aceptados: <strong class="text-[var(--text)]">JPG, JPEG, PNG, WEBP</strong></li>
                  </ul>
                </div>
              </div>
            </div>
            <input id="imagenes-input" type="file" name="imagenes[]" accept="image/*" multiple class="hidden" />
            <label for="imagenes-input" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 cursor-pointer">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
              </svg>
              Seleccionar imágenes
            </label>
            <div id="imagenes-preview" class="mt-3 grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3"></div>
            <div id="imagenes-counter" class="text-xs text-[var(--text-muted)] mt-2" style="display:none;">
              <span id="imagenes-count">0</span> / 5 imágenes seleccionadas
            </div>
          </div>
          <div>
            <label class="block text-sm mb-1">Adjuntar documentos</label>
            <input id="documentos-input" type="file" name="documentos[]" multiple class="hidden" />
            <label for="documentos-input" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 cursor-pointer">Elegir documentos</label>
            <div id="documentos-preview" class="mt-2 text-sm"></div>
          </div>

          <div class="lg:col-span-2 mt-2">
            <button class="deep-ui-button px-5 py-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] w-full md:w-auto">Guardar requerimiento</button>
          </div>
        </form>
      </section>
      <?php elseif ($tab === 'detalle' || $tab === 'editar'): ?>
      <?php
        $viewId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $detalle = null;
        $responsablesDetalle = [];
        $adjuntosImg = [];
        $adjuntosDoc = [];
        if ($viewId > 0) {
          try {
            $st = $db->prepare('SELECT r.*, e.nombre AS empresa_nombre, e.rut AS empresa_rut FROM requerimientos r INNER JOIN empresas e ON e.id = r.empresa_id WHERE r.id = :id LIMIT 1');
            $st->execute([':id'=>$viewId]);
            $detalle = $st->fetch(PDO::FETCH_ASSOC) ?: null;
          } catch (Throwable $e) { $detalle = null; }
          $creadorNombre = '';
          $creadorAvatar = '';
          if ($detalle && isset($detalle['creado_por'])) {
            try {
              $stU = $db->prepare('SELECT nombre, avatar FROM usuarios WHERE id = :id LIMIT 1');
              $stU->execute([':id'=>(int)$detalle['creado_por']]);
              $rowU = $stU->fetch(PDO::FETCH_ASSOC) ?: null;
              if ($rowU) { $creadorNombre = (string)($rowU['nombre'] ?? ''); $creadorAvatar = (string)($rowU['avatar'] ?? ''); }
            } catch (Throwable $e) { $creadorNombre = ''; }
          }
          if ($detalle) {
            try {
              $st = $db->prepare('SELECT u.id, u.nombre, u.avatar FROM requerimiento_responsables rr INNER JOIN usuarios u ON u.id = rr.usuario_id WHERE rr.requerimiento_id = :id ORDER BY u.nombre ASC');
              $st->execute([':id'=>$viewId]);
              $responsablesDetalle = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $responsablesDetalle = []; }
            try {
              $st = $db->prepare('SELECT tipo, ruta, nombre_original FROM requerimiento_adjuntos WHERE requerimiento_id = :id ORDER BY id DESC');
              $st->execute([':id'=>$viewId]);
              $adjs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
              foreach ($adjs as $a) {
                if (($a['tipo'] ?? '') === 'imagen') $adjuntosImg[] = $a; else $adjuntosDoc[] = $a;
              }
            } catch (Throwable $e) { $adjuntosImg = []; $adjuntosDoc = []; }
          }
        }
      ?>
      <section class="deep-ui-card p-0 overflow-hidden">
        <?php if ($tab === 'editar'): ?>
        <div class="p-6 border-b border-[var(--border)] bg-gradient-to-r from-[var(--primary-bg)] to-[var(--accent)]">
          <div class="flex items-center justify-between gap-3 flex-wrap">
            <div>
              <h2 class="text-2xl font-bold text-[var(--text)] flex items-center gap-3">
                <svg class="w-6 h-6 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                </svg>
                Editar Requerimiento #<?= (int)$detalle['id'] ?>
              </h2>
              <p class="text-[var(--text-muted)] mt-1">Actualiza los datos y la ubicación del requerimiento.</p>
            </div>
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 w-full sm:w-auto mt-2 sm:mt-0 sm:ml-auto">
              <a href="?tab=detalle&id=<?= (int)$detalle['id'] ?>" class="deep-ui-button px-3 py-2 rounded-xl flex items-center gap-2 w-full sm:w-auto">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                </svg>
                Cancelar
              </a>
            </div>
          </div>
        </div>
        <?php endif; ?>
        <div class="p-6">
          <?php if (!$detalle): ?>
            <div class="text-[var(--text-muted)]">No se encontró el requerimiento.</div>
          <?php else: ?>
            <?php
              $estadoLabel = $detalle['estado']==='en_proceso' ? 'En proceso' : ucfirst(str_replace('_',' ',$detalle['estado']));
              $prioClass = 'badge-prioridad-baja';
              if ($detalle['prioridad']==='alta') $prioClass = 'badge-prioridad-alta';
              elseif ($detalle['prioridad']==='media') $prioClass = 'badge-prioridad-media';
              $estadoClass = 'badge-pendiente';
              if ($detalle['estado']==='en_proceso') $estadoClass = 'badge-en-proceso';
              elseif ($detalle['estado']==='completado') $estadoClass = 'badge-completado';
            ?>
            <?php if ($tab === 'editar'): ?>
              <form id="req-edit-form" action="requerimientos/update.php" method="post" enctype="multipart/form-data" class="space-y-6">
                <input type="hidden" name="__action" value="update_requerimiento" />
                <input type="hidden" name="id" value="<?= (int)$detalle['id'] ?>" />
                <input type="hidden" name="imagenes_eliminar" id="imagenes-eliminar" value="" />
                <input type="hidden" name="documentos_eliminar" id="documentos-eliminar" value="" />
                
                <!-- Información básica -->
                <div class="deep-ui-card p-6">
                  <div class="flex items-center gap-2 mb-4">
                    <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                    <h3 class="text-lg font-semibold">Información Básica</h3>
                  </div>
                  
                  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <div>
                      <label class="block text-sm font-medium mb-2">Empresa</label>
                      <select id="empresa_id_edit" name="empresa_id" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required>
                        <?php foreach ($empresas as $e): ?>
                          <option value="<?= (int)$e['id'] ?>" data-rut="<?= htmlspecialchars((string)$e['rut'], ENT_QUOTES, 'UTF-8') ?>" <?= (int)$e['id']===(int)$detalle['empresa_id']?'selected':'' ?>><?= htmlspecialchars((string)$e['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div>
                      <label class="block text-sm font-medium mb-2">RUT</label>
                      <input id="empresa_rut_edit" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" value="<?= htmlspecialchars((string)($detalle['empresa_rut'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Se autocompleta" readonly />
                    </div>
                  </div>

                  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mt-4">
                    <div>
                      <label class="block text-sm font-medium mb-2">Título</label>
                      <input name="titulo" value="<?= htmlspecialchars((string)$detalle['titulo'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
                    </div>
                    <div>
                      <label class="block text-sm font-medium mb-2">Técnicos asignados</label>
                      <?php $selectedResp = array_map('intval', array_column($responsablesDetalle, 'id')); ?>
                      <div id="resp-picker-edit" class="w-full"></div>
                      <select id="select-tecnico-edit" name="responsables[]" multiple class="hidden w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm min-h-[44px]">
                        <?php foreach ($usuarios as $u): ?>
                          <option value="<?= (int)$u['id'] ?>" <?= in_array((int)$u['id'], $selectedResp, true)?'selected':'' ?>><?= htmlspecialchars((string)$u['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                      </select>
                      <div class="text-xs text-[var(--text-muted)] mt-1">Usa el selector para agregar técnicos. Usa la X para quitar.</div>
                    </div>
                  </div>
                  
                  <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-4">
                    <div>
                      <label class="block text-sm font-medium mb-2">Prioridad</label>
                      <select name="prioridad" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                        <?php foreach(['alta'=>'Alta','media'=>'Media','baja'=>'Baja'] as $k=>$v): ?>
                          <option value="<?= $k ?>" <?= $detalle['prioridad']===$k?'selected':'' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div>
                      <label class="block text-sm font-medium mb-2">Estado</label>
                      <select name="estado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                        <?php foreach(['pendiente'=>'Pendiente','en_proceso'=>'En proceso','completado'=>'Completado'] as $k=>$v): ?>
                          <option value="<?= $k ?>" <?= $detalle['estado']===$k?'selected':'' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    
                  </div>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                  <div class="lg:col-span-2 space-y-6">
                    <div class="deep-ui-card p-6">
                      <div class="flex items-center gap-2 mb-4">
                        <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                        </svg>
                        <h3 class="text-lg font-semibold">Descripción</h3>
                      </div>
                      <textarea name="descripcion" rows="6" placeholder="Describe el requerimiento con detalles relevantes" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm"><?= htmlspecialchars((string)$detalle['descripcion'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                    
                    <div class="deep-ui-card p-6">
                      <div class="flex items-center gap-2 mb-4">
                        <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                        <h3 class="text-lg font-semibold">Fechas Importantes</h3>
                      </div>
                      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                          <label class="block text-sm font-medium mb-2">Fecha estimada P.M</label>
                          <input type="date" name="fecha_estimada" value="<?= htmlspecialchars((string)$detalle['fecha_estimada'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                        </div>
                        <div>
                          <label class="block text-sm font-medium mb-2">Fecha límite</label>
                          <input type="date" name="fecha_limite" value="<?= htmlspecialchars((string)$detalle['fecha_limite'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                        </div>
                      </div>
                    </div>
                    <div class="deep-ui-card p-6">
                      <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-4 gap-2">
                        <div class="flex items-center gap-2 w-full">
                          <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path>
                          </svg>
                          <h3 class="text-lg font-semibold">Ubicación</h3>
                        </div>
                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 w-full sm:w-auto mt-2 sm:mt-0">
                          <?php $hasCoords = ($detalle['lat'] !== null && $detalle['lat'] !== '' && $detalle['lng'] !== null && $detalle['lng'] !== ''); ?>
                          <button type="button" id="toggle-map-edit" class="deep-ui-button px-3 py-2 rounded-lg flex items-center gap-2 w-full sm:w-auto justify-center">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                            </svg>
                            Seleccionar ubicación
                          </button>
                          <?php if ($hasCoords): ?>
                            <a class="deep-ui-button px-3 py-2 rounded-lg text-sm flex items-center gap-2 w-full sm:w-auto justify-center" target="_blank" href="https://www.google.com/maps?q=<?= urlencode((string)$detalle['lat'] . ',' . (string)$detalle['lng']) ?>">
                              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"></path>
                              </svg>
                              Abrir en Maps
                            </a>
                          <?php endif; ?>
                        </div>
                      </div>
                      <div id="map-edit-wrapper" class="space-y-2 hidden">
                        <div class="flex items-center gap-2">
                          <input type="text" id="geocode-edit" placeholder="Buscar dirección o lugar..." class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                          <button type="button" id="geocode-edit-btn" class="deep-ui-button px-3 py-2 rounded-lg" aria-label="Buscar ubicación">🔍</button>
                        </div>
                        <div id="map-detail" class="bg-[var(--accent)] rounded-xl" style="height: 280px"></div>
                        <input type="hidden" name="lat" id="edit-lat" value="<?= htmlspecialchars((string)$detalle['lat'], ENT_QUOTES, 'UTF-8') ?>" />
                        <input type="hidden" name="lng" id="edit-lng" value="<?= htmlspecialchars((string)$detalle['lng'], ENT_QUOTES, 'UTF-8') ?>" />
                      </div>
                      
                    </div>
                    
                  </div>
                  <div class="space-y-6">
                    <div class="deep-ui-card p-6">
                      <div class="flex items-center gap-2 mb-3">
                        <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                        <h3 class="text-lg font-semibold">Imágenes actuales</h3>
                        <?php $__countImgs = isset($adjuntosImg) ? count($adjuntosImg) : 0; ?>
                        <span class="badge badge-gray text-[10px] px-1.5 py-0.5 ml-1"><?php echo $__countImgs; ?></span>
                        </div>
                      
                          <div class="mb-3 p-3 bg-[var(--accent)] rounded-lg border border-[var(--border)]">
                            <div class="flex items-start gap-2">
                              <svg class="w-5 h-5 text-[var(--primary)] flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                              </svg>
                              <div class="text-xs text-[var(--text)]">
                                <p class="font-medium mb-1">Especificaciones de las imágenes:</p>
                                <ul class="space-y-0.5 text-[var(--text-muted)]">
                                  <li>• Máximo: <strong class="text-[var(--text)]">5 imágenes nuevas</strong></li>
                                  <li>• Tamaño máximo por imagen: <strong class="text-[var(--text)]">10 MB</strong></li>
                                  <li>• Formatos aceptados: <strong class="text-[var(--text)]">JPG, JPEG, PNG, WEBP</strong></li>
                                </ul>
                              </div>
                            </div>
                          </div>

                          <input id="imagenes-input-edit" type="file" name="imagenes[]" accept="image/*" multiple class="hidden" />
                      <label for="imagenes-input-edit" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 cursor-pointer w-full sm:w-auto">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                            </svg>
                            Seleccionar imágenes
                          </label>
                          <div id="imagenes-counter-edit" class="text-xs text-[var(--text-muted)] mt-2" style="display:none;">
                            <span id="imagenes-count-edit">0</span> / 5 imágenes seleccionadas
                          </div>

                      <div class="mt-3 text-xs text-[var(--text-muted)]">Nuevas imágenes (previsualización)</div>
                      <div id="imagenes-preview-edit" class="mt-2 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3"></div>
                      </div>
                      <?php if (empty($adjuntosImg)): ?>
                        <div class="text-center py-6">
                          <svg class="w-12 h-12 text-[var(--text-muted)] mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                          </svg>
                          <p class="text-sm text-[var(--text-muted)]">Sin imágenes adjuntas</p>
                        </div>
                      <?php else: ?>
                        <div class="text-xs text-[var(--text-muted)] mb-2">Imágenes actuales</div>
                        <div id="imagenes-actuales-grid" class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3">
                          <?php foreach ($adjuntosImg as $index => $a): ?>
                            <div class="group relative overflow-hidden rounded-xl border border-[var(--border)] bg-[var(--card)] hover:shadow-lg transition-all duration-200" data-adjunto-item data-ruta="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" data-marked="0">
                              <a href="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="block">
                                <img 
                                  src="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" 
                                  alt="Imagen del requerimiento" 
                                  class="w-full aspect-square object-cover group-hover:scale-105 transition-transform duration-200"
                                  onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
                                />
                                <div class="w-full aspect-square bg-[var(--accent)] flex items-center justify-center" style="display:none;">
                                  <svg class="w-6 h-6 text-[var(--text-muted)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                                  </svg>
                                </div>
                              </a>
                              <button type="button" class="absolute top-1 right-1 w-7 h-7 bg-red-500 text-white rounded-full flex items-center justify-center opacity-100 md:opacity-0 md:group-hover:opacity-100 transition-opacity duration-200 hover:bg-red-600" onclick="deleteImage(<?= $index ?>, '<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>')">
                                <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                </svg>
                              </button>
                            </div>
                          <?php endforeach; ?>
                        </div>
                        
                      <?php endif; ?>
                    </div>
                    
                    <div class="deep-ui-card p-6">
                      <div class="flex items-center justify-between mb-3">
                        <div class="flex items-center gap-2">
                        <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                        </svg>
                        <h3 class="text-lg font-semibold">Documentos Actuales</h3>
                        </div>
                        <div>
                          <input id="documentos-input-edit" type="file" name="documentos[]" multiple class="hidden" />
                          <label for="documentos-input-edit" class="deep-ui-button px-3 py-1.5 rounded-lg inline-flex items-center gap-2 cursor-pointer">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                            Agregar
                          </label>
                        </div>
                      </div>
                      <?php if (empty($adjuntosDoc)): ?>
                        <div class="text-center py-6">
                          <svg class="w-12 h-12 text-[var(--text-muted)] mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                          </svg>
                          <p class="text-sm text-[var(--text-muted)]">Sin documentos adjuntos</p>
                        </div>
                      <?php else: ?>  
                        <div id="documentos-actuales-list" class="space-y-2">
                          <?php foreach ($adjuntosDoc as $a): ?>
                            <div class="relative group p-0.5 rounded-lg bg-[var(--accent)] hover:bg-[var(--card)] transition-colors" data-adjunto-item data-ruta="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" data-marked="0">
                              <button type="button" class="flex items-center gap-3 p-3 rounded-lg w-full text-left" onclick="toggleAdjDeleteItem(this.closest('[data-adjunto-item]'), '<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>', 'documentos')">
                              <svg class="w-5 h-5 text-[var(--text-muted)] group-hover:text-[var(--primary)] transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                              </svg>
                              <span class="text-sm text-[var(--text)] group-hover:text-[var(--primary)] transition-colors truncate">
                                <?= htmlspecialchars((string)($a['nombre_original'] ?: basename((string)$a['ruta'])), ENT_QUOTES, 'UTF-8') ?>
                              </span>
                                <span class="ml-auto text-xs px-2 py-0.5 rounded bg-black/40 text-white opacity-0 group-hover:opacity-100 transition-opacity" data-overlay>×</span>
                              </button>
                            </div>
                          <?php endforeach; ?>
                        </div>
                        <div id="documentos-preview-edit" class="mt-2 text-sm"></div>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>
                
                <!-- Botones de acción -->
                <div class="flex items-center justify-end gap-3 pt-4 border-t border-[var(--border)] flex-wrap sticky bottom-0 bg-[var(--card)]/90 backdrop-blur supports-[backdrop-filter]:backdrop-blur-sm z-10 px-3 py-3 rounded-b-xl">
                  <a href="?tab=detalle&id=<?= (int)$detalle['id'] ?>" class="deep-ui-button px-4 py-2 rounded-xl flex items-center gap-2 w-full sm:w-auto">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                    Cancelar
                  </a>
                  <button type="submit" class="deep-ui-button px-6 py-2 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] flex items-center gap-2 w-full sm:w-auto">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                    </svg>
                    Actualizar Requerimiento
                  </button>
                </div>
              </form>
            <?php else: ?>
            <!-- Header con acciones -->
            <div class="p-3 border-b border-[var(--border)]">
              <div class="flex items-center justify-between gap-3 flex-wrap">
              <div class="flex items-center gap-3">
                <a href="?tab=ver" class="deep-ui-button px-3 py-2 rounded-xl flex items-center gap-2 w-full sm:w-auto">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                  </svg>
                  Volver
                </a>
                </div>
                <!-- Editar y eliminar requerimiento -->
                <div class="flex items-center gap-2">
                  <!-- Desktop: botones separados -->
                  <div class="hidden md:flex items-center gap-2">
                    <a href="?tab=editar&id=<?= (int)$_GET['id'] ?>" class="deep-ui-button px-4 py-2 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] flex items-center gap-2">
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                      </svg>
                      Editar
                    </a>
                    <button type="button" onclick="confirmDeleteReq(<?= (int)$detalle['id'] ?>, '<?= htmlspecialchars((string)$detalle['titulo'], ENT_QUOTES, 'UTF-8') ?>')" class="deep-ui-button px-4 py-2 rounded-xl bg-red-50 text-red-600 ring-1 ring-red-200 hover:bg-red-100 flex items-center gap-2">
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                      </svg>
                      Eliminar
                    </button>
                  </div>
                  
                  <!-- Mobile: menú desplegable -->
                  <div class="md:hidden relative">
                    <button type="button" id="actions-menu-btn-req" class="deep-ui-button px-4 py-2 rounded-xl flex items-center gap-2 w-full">
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 5v.01M12 12v.01M12 19v.01M12 6a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2z"></path>
                      </svg>
                      Acciones
                      <svg class="w-4 h-4 ml-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                      </svg>
                    </button>
                    
                    <div id="actions-menu-req" class="hidden absolute right-0 top-full mt-2 w-48 bg-[var(--card)] border border-[var(--border)] rounded-xl shadow-lg z-10">
                      <div class="py-1">
                        <a href="?tab=editar&id=<?= (int)$_GET['id'] ?>" class="flex items-center gap-3 px-4 py-3 text-sm hover:bg-[var(--accent)] transition-colors">
                          <svg class="w-4 h-4 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                          </svg>
                          Editar
                        </a>
                        <button type="button" onclick="confirmDeleteReq(<?= (int)$detalle['id'] ?>, '<?= htmlspecialchars((string)$detalle['titulo'], ENT_QUOTES, 'UTF-8') ?>')" class="w-full flex items-center gap-3 px-4 py-3 text-sm text-red-600 hover:bg-red-50 transition-colors">
                          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                          </svg>
                          Eliminar
                        </button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Información principal del requerimiento -->
            <div class="p-3">
              <div class="flex items-start justify-between gap-4 mb-4">
                <div class="flex-1">
                  <div class="flex items-center gap-3 mb-2">
                    <span class="text-sm text-[var(--text-muted)] font-medium">Requerimiento</span>
                    <span class="text-lg md:text-2xl font-bold text-[var(--text)]">#<?= (int)$detalle['id'] ?></span>
                    <span class="badge <?= $prioClass ?> text-xs px-2 py-1"><?= htmlspecialchars(ucfirst((string)$detalle['prioridad']), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
                      <?php if ($detalle['estado'] === 'completado'): ?>
                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                      <?php endif; ?>
                      <?= htmlspecialchars($estadoLabel, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                  </div>
                  <h1 class="text-xl md:text-3xl font-bold text-[var(--text)] mb-0.5"><?= htmlspecialchars((string)$detalle['titulo'], ENT_QUOTES, 'UTF-8') ?></h1>
                        <?php if ($creadorNombre !== ''): ?>
                  <div class="flex items-center gap-2 mb-2">
                    <span class="text-xs text-[var(--text-muted)]">Creado por</span>
                    <span class="inline-flex items-center gap-2">
                      <?php if ($creadorAvatar !== ''): ?>
                        <img src="<?= htmlspecialchars($creadorAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($creadorNombre, ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 rounded-full object-cover" />
                        <?php else: ?>
                        <span class="w-5 h-5 rounded-full bg-[var(--accent)] flex items-center justify-center">
                          <span class="text-[10px] font-semibold text-[var(--primary)]"><?= htmlspecialchars(mb_strtoupper(mb_substr($creadorNombre, 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                        </span>
                        <?php endif; ?>
                      <span class="text-sm font-medium truncate max-w-[160px]"><?= htmlspecialchars($creadorNombre, ENT_QUOTES, 'UTF-8') ?></span>
                    </span>
                  </div>
                  <?php endif; ?>
                  
                  <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                    <!-- Empresa / Datos principales -->
                    <div class="deep-ui-card p-3">
                      <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-3 gap-y-1">
                        <div class="text-xs text-[var(--text-muted)]">Empresa</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['empresa_nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-xs text-[var(--text-muted)]">RUT</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)($detalle['empresa_rut'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-xs text-[var(--text-muted)]">Prioridad</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars(ucfirst((string)$detalle['prioridad']), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-xs text-[var(--text-muted)]">Estado</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate">
                          <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
                            <?php if ($detalle['estado'] === 'completado'): ?>
                              <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                              </svg>
                            <?php endif; ?>
                            <?= htmlspecialchars($estadoLabel, ENT_QUOTES, 'UTF-8') ?>
                          </span>
                        </div>
                      </div>
                    </div>
                    
                    <!-- Fechas importantes -->
                    <div class="deep-ui-card p-3">
                      <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-3 gap-y-1">
                        <div class="text-xs text-[var(--text-muted)]">Ingreso</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['fecha_ingreso'], ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-xs text-[var(--text-muted)]">Estimada P.M</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['fecha_estimada'], ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="text-xs text-[var(--text-muted)]">Límite</div>
                        <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['fecha_limite'], ENT_QUOTES, 'UTF-8') ?></div>
                      </div>
                    </div>

                    <!-- Técnicos asignados -->
                    <div class="deep-ui-card p-3">
                      <div class="flex items-center gap-2 mb-2">
                        <h3 class="text-sm font-medium">Técnicos asignados</h3>
                        <span class="badge badge-gray text-[10px] px-1.5 py-0.5"><?= count($responsablesDetalle) ?></span>
                      </div>
                        <?php if (empty($responsablesDetalle)): ?>
                        <div class="text-sm text-[var(--text-muted)]">Sin asignar</div>
                        <?php else: ?>
                        <div class="flex flex-wrap gap-1.5">
                            <?php foreach ($responsablesDetalle as $ru): ?>
                            <div class="flex items-center gap-1.5 px-2 py-1 bg-[var(--accent)] rounded-lg">
                              <?php if (!empty($ru['avatar'])): ?>
                                <img src="<?= htmlspecialchars((string)$ru['avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$ru['nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 rounded-full object-cover" />
                              <?php else: ?>
                                <div class="w-5 h-5 bg-[var(--primary-bg)] rounded-full flex items-center justify-center">
                                  <span class="text-[10px] font-medium text-[var(--primary)]"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$ru['nombre'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                          </div>
                        <?php endif; ?>
                              <span class="text-xs font-medium text-[var(--text)] truncate max-w-[120px]"><?= htmlspecialchars((string)$ru['nombre'], ENT_QUOTES, 'UTF-8') ?></span>
                      </div>
                          <?php endforeach; ?>
                    </div>
                      <?php endif; ?>
                  </div>
                </div>
              </div>
              </div>
            </div>

            <!-- Contenido principal -->
            <?php $hasDocs = !empty($adjuntosDoc); ?>
            <div class="grid grid-cols-1 <?= $hasDocs ? 'lg:grid-cols-3' : 'lg:grid-cols-1' ?> gap-4">
              <!-- Columna principal -->
              <div class="lg:col-span-2 space-y-4">
                <!-- Descripción -->
                <div class="deep-ui-card p-3">
                  <div class="flex items-center gap-2 mb-4">
                    <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <h2 class="text-xl font-semibold">Descripción</h2>
                  </div>
                  <div class="prose prose-sm max-w-none">
                    <div class="text-[var(--text)] leading-relaxed">
                      <?= nl2br(htmlspecialchars(trim((string)$detalle['descripcion']), ENT_QUOTES, 'UTF-8')) ?>
                    </div>
                  </div>
                </div>

                <!-- Imágenes (mover al cuerpo principal como en OT) -->
                <?php if (!empty($adjuntosImg)): ?>
                <div class="deep-ui-card p-3">
                  <div class="flex items-center gap-2 mb-4">
                    <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                    </svg>
                    <h3 class="text-lg font-semibold">Imágenes</h3>
                    <span class="badge badge-gray text-xs"><?= count($adjuntosImg) ?> imagen<?= count($adjuntosImg)!==1?'es':'' ?></span>
                  </div>
                  <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8 gap-3">
                    <?php foreach ($adjuntosImg as $a): ?>
                      <div class="group relative overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] hover:shadow-lg transition-all duration-200">
                        <a href="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="block">
                          <img 
                            src="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" 
                            alt="Imagen" 
                            class="w-full aspect-square object-cover group-hover:scale-105 transition-transform duration-200"
                            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
                          />
                          <div class="w-full aspect-square bg-[var(--accent)] flex items-center justify-center" style="display:none;">
                            <svg class="w-6 h-6 text-[var(--text-muted)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                            </svg>
                          </div>
                        </a>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>
                <?php endif; ?>

                <!-- Ubicación -->
                <div class="deep-ui-card p-3">
                  <div class="flex items-center justify-between mb-4 gap-2 flex-wrap">
                    <div class="flex items-center gap-2">
                      <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path>
                      </svg>
                      <h2 class="text-xl font-semibold">Ubicación</h2>
                    </div>
                    <?php $hasCoords = ($detalle['lat'] !== null && $detalle['lat'] !== '' && $detalle['lng'] !== null && $detalle['lng'] !== ''); ?>
                    <?php if ($hasCoords): ?>
                  <a class="deep-ui-button px-3 py-2 rounded-lg text-sm flex items-center gap-2 w-full sm:w-auto" target="_blank" href="https://www.google.com/maps?q=<?= urlencode((string)$detalle['lat'] . ',' . (string)$detalle['lng']) ?>">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"></path>
                        </svg>
                        Abrir en Maps
                      </a>
                    <?php endif; ?>
                  </div>
                  <?php if ($hasCoords): ?>
                    <div id="location-text" class="p-4 bg-[var(--accent)] rounded-xl text-sm">
                      <?= htmlspecialchars((string)$detalle['lat'], ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars((string)$detalle['lng'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                  <?php else: ?>
                    <div class="text-sm text-[var(--text-muted)] p-4 bg-[var(--accent)] rounded-xl">Sin ubicación registrada.</div>
                  <?php endif; ?>
                </div>
              </div>

              <!-- Sidebar (solo si hay documentos) -->
              <?php if (!empty($adjuntosDoc)): ?>
              <div class="space-y-4">

                <!-- Documentos adjuntos -->
                <div class="deep-ui-card p-3">
                  <div class="flex items-center gap-2 mb-4">
                    <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <h3 class="text-lg font-semibold">Documentos</h3>
                    <?php if (!empty($adjuntosDoc)): ?>
                      <span class="badge badge-gray text-xs"><?= count($adjuntosDoc) ?> archivo<?= count($adjuntosDoc)!==1?'s':'' ?></span>
                    <?php endif; ?>
                  </div>
                  <?php if (empty($adjuntosDoc)): ?>
                    <div class="text-center py-8">
                      <svg class="w-12 h-12 text-[var(--text-muted)] mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                      </svg>
                      <p class="text-sm text-[var(--text-muted)]">Sin documentos adjuntos</p>
                    </div>
                  <?php else: ?>
                    <div class="space-y-2">
                      <?php foreach ($adjuntosDoc as $a): ?>
                        <a href="<?= htmlspecialchars((string)$a['ruta'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="flex items-center gap-3 p-3 rounded-lg bg-[var(--accent)] hover:bg-[var(--card)] transition-colors group">
                          <svg class="w-5 h-5 text-[var(--text-muted)] group-hover:text-[var(--primary)] transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                          </svg>
                          <span class="text-sm text-[var(--text)] group-hover:text-[var(--primary)] transition-colors truncate">
                            <?= htmlspecialchars((string)($a['nombre_original'] ?: basename((string)$a['ruta'])), ENT_QUOTES, 'UTF-8') ?>
                          </span>
                          <svg class="w-4 h-4 text-[var(--text-muted)] group-hover:text-[var(--primary)] transition-colors ml-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"></path>
                          </svg>
                        </a>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <script>
              (function(){
            // Función para eliminar imágenes existentes (igual que ordenes_trabajo.php)
            window.deleteImage = function(index, ruta) {
              // Agregar la ruta a la lista de imágenes a eliminar
              const eliminarInput = document.getElementById('imagenes-eliminar');
              const rutasActuales = eliminarInput.value ? eliminarInput.value.split(',') : [];
              if (!rutasActuales.includes(ruta)) {
                rutasActuales.push(ruta);
                eliminarInput.value = rutasActuales.join(',');
              }
              
              // Eliminar la imagen visualmente
              const imagenElement = event.target.closest('.group');
              if (imagenElement) {
                imagenElement.remove();
              }
            };

            // Previsualización unificada usando setupFilePreview como en crear

            // Previsualizar y anexar nuevos documentos a la lista de actuales
            (function(){
              var input = document.getElementById('documentos-input-edit');
              var list = document.getElementById('documentos-actuales-list');
              if (!input || !list) return;
              input.addEventListener('change', function(){
                var files = Array.from(input.files || []);
                if (!files.length) return;
                files.forEach(function(file){
                  try {
                    var wrapper = document.createElement('div');
                    wrapper.className = 'relative group p-0.5 rounded-lg bg-[var(--accent)] hover:bg-[var(--card)] transition-colors';
                    // Vista compacta del documento
                    var row = document.createElement('div');
                    row.className = 'flex items-center gap-3 p-3 rounded-lg';
                    var icon = document.createElement('svg'); icon.setAttribute('viewBox','0 0 24 24'); icon.className='w-5 h-5 text-[var(--text-muted)]'; icon.innerHTML='<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />'; icon.setAttribute('fill','none'); icon.setAttribute('stroke','currentColor');
                    var name = document.createElement('span'); name.className='text-sm text-[var(--text)] truncate'; name.textContent = file.name;
                    var remove = document.createElement('span'); remove.className='ml-auto text-xs px-2 py-0.5 rounded bg-red-500 text-white cursor-pointer'; remove.textContent='×';
                    remove.addEventListener('click', function(){
                      var dt = new DataTransfer();
                      Array.from(input.files).forEach(function(f){ if (f !== file) dt.items.add(f); });
                      input.files = dt.files; wrapper.remove();
                    });
                    row.appendChild(icon); row.appendChild(name); row.appendChild(remove); wrapper.appendChild(row); list.appendChild(wrapper);
                  } catch(_){}
                });
              });
            })();


                const el = document.getElementById('map-detail');
                const locationText = document.getElementById('location-text');
                // If in detail view with coords, fill location text regardless of map
                (async function(){
                  const latVal = <?= $detalle['lat'] !== null && $detalle['lat'] !== '' ? json_encode((float)$detalle['lat']) : 'null' ?>;
                  const lngVal = <?= $detalle['lng'] !== null && $detalle['lng'] !== '' ? json_encode((float)$detalle['lng']) : 'null' ?>;
                  if (locationText && latVal !== null && lngVal !== null){
                    try{
                      const resp = await fetch('requerimientos/api.php?__action=reverse&lat=' + encodeURIComponent(latVal) + '&lng=' + encodeURIComponent(lngVal));
                      if (resp.ok){ const data = await resp.json(); if (data) { locationText.textContent = (function(){ try { const a = data.address || {}; const line1 = [a.road, a.house_number].filter(Boolean).join(' '); const city = a.city || a.town || a.village || a.county || ''; const state = a.state || ''; const parts = [line1 || (data.name || ''), city, state].filter(Boolean); let txt = parts.join(', '); if (!txt) txt = data.display_name || ''; return txt; } catch(_) { return data.display_name || ''; } })(); } }
                    } catch(_){ /* ignore */ }
                  }
                })();
                const toggleEdit = document.getElementById('toggle-map-edit');
                const wrap = document.getElementById('map-edit-wrapper');
                if (el && window.L) {
                  const isEdit = <?= json_encode($tab==='editar') ?>;
                  let map = null; let marker = null;
                  function ensureEditMap(){
                    if (map) return;
                    map = L.map('map-detail', { zoomControl: true, attributionControl: true });
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(map);
                    const lat = <?= $detalle['lat'] !== null && $detalle['lat'] !== '' ? json_encode((float)$detalle['lat']) : 'null' ?>;
                    const lng = <?= $detalle['lng'] !== null && $detalle['lng'] !== '' ? json_encode((float)$detalle['lng']) : 'null' ?>;
                    const defaultLatLng = [-33.4489, -70.6693];
                    if (lat !== null && lng !== null) {
                      map.setView([lat, lng], 14);
                      marker = L.marker([lat, lng], { draggable: isEdit }).addTo(map);
                      // Prefill address field in edit from existing coords
                      if (isEdit) {
                        setTimeout(async ()=>{
                          const ge = document.getElementById('geocode-edit');
                          const r = await reverseGeocodeEdit(lat, lng);
                          if (ge && r) { ge.value = conciseName(r) || ge.value; }
                        }, 0);
                      }
                      // For detail view: fill location text
                      if (!isEdit && locationText){
                        (async ()=>{ const r = await reverseGeocodeEdit(lat, lng); if (r) locationText.textContent = conciseName(r); })();
                      }
                    } else {
                      map.setView(defaultLatLng, 12);
                    }
                    if (isEdit) {
                      if (marker) marker.on('dragend', syncEditLatLng);
                      map.on('click', function(ev){
                        if (!marker) { marker = L.marker(ev.latlng, { draggable: true }).addTo(map); marker.on('dragend', syncEditLatLng); }
                        else { marker.setLatLng(ev.latlng); }
                        syncEditLatLng({ target: { getLatLng: () => ev.latlng } });
                      });
                    }
                  }
                  async function reverseGeocodeEdit(lat, lng){
                    try{
                      const resp = await fetch('requerimientos/api.php?__action=reverse&lat=' + encodeURIComponent(lat) + '&lng=' + encodeURIComponent(lng));
                      if (!resp.ok) return null;
                      return await resp.json();
                    } catch(_){ return null; }
                  }
                  async function syncEditLatLng(ev){ const p = ev.target.getLatLng(); const la = document.getElementById('edit-lat'); const ln = document.getElementById('edit-lng'); if (la) la.value = p.lat.toFixed(6); if (ln) ln.value = p.lng.toFixed(6); const ge = document.getElementById('geocode-edit'); const r = await reverseGeocodeEdit(p.lat, p.lng); if (ge && r) { ge.value = conciseName(r) || ge.value; } }
                  if (toggleEdit && wrap){ toggleEdit.addEventListener('click', function(){ wrap.classList.toggle('hidden'); if (!wrap.classList.contains('hidden')) { ensureEditMap(); setTimeout(async ()=>{ map?.invalidateSize(); if (marker) { const p = marker.getLatLng(); const ge = document.getElementById('geocode-edit'); const r = await reverseGeocodeEdit(p.lat, p.lng); if (ge && r) { ge.value = conciseName(r) || ge.value; } } }, 80); } }); }
                  if (isEdit && wrap) { wrap.classList.remove('hidden'); ensureEditMap(); setTimeout(()=>{ map?.invalidateSize(); }, 60); }
                  if (!isEdit) { ensureEditMap(); }
                  // Geocoding búsqueda para editar
                  // Entrada manual editar
                  const rawEdit = document.getElementById('location-edit-raw');
                  const rawEditApply = document.getElementById('location-edit-apply');
                  const editFromFields = document.getElementById('location-edit-from-fields');
                  function setEditFromCoords(coords){ ensureEditMap(); map.setView([coords.lat, coords.lng], 15); if (!marker) marker = L.marker([coords.lat, coords.lng], { draggable: true }).addTo(map); else marker.setLatLng([coords.lat, coords.lng]); syncEditLatLng({ target: { getLatLng: () => ({ lat: coords.lat, lng: coords.lng }) } }); }
                  if (rawEdit && rawEditApply){ rawEditApply.addEventListener('click', function(){ const txt = rawEdit.value; const m = txt ? txt.trim().match(/@(-?\d+\.\d+),(-?\d+\.\d+)/) : null; const m2 = txt ? txt.trim().match(/(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)/) : null; let coords = null; if (m) coords = { lat: parseFloat(m[1]), lng: parseFloat(m[2]) }; else if (m2) coords = { lat: parseFloat(m2[1]), lng: parseFloat(m2[2]) }; if (!coords) return; setEditFromCoords(coords); }); }
                  if (editFromFields){ editFromFields.addEventListener('click', function(){ const la = parseFloat(document.getElementById('edit-lat').value); const ln = parseFloat(document.getElementById('edit-lng').value); if (!isFinite(la) || !isFinite(ln)) return; setEditFromCoords({ lat: la, lng: ln }); }); }
                }
              })();
            </script>
          <?php endif; ?>
        </div>
      </section>
      <?php else: ?>
      <?php
        // Filtros y listado de requerimientos (paginado)
        $qTerm = trim((string)($_GET['q'] ?? ''));
        $fEstado = trim((string)($_GET['estado'] ?? ''));
        $fPrioridad = trim((string)($_GET['prioridad'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 10; $offset = ($page - 1) * $perPage;
        $params = [];
        $where = [];
        if ($qTerm !== '') { $where[] = '(r.titulo LIKE :q OR r.descripcion LIKE :q)'; $params[':q'] = "%$qTerm%"; }
        if ($fEstado !== '' && in_array($fEstado, ['pendiente','en_proceso','completado'], true)) { $where[] = 'r.estado = :es'; $params[':es'] = $fEstado; }
        if ($fPrioridad !== '' && in_array($fPrioridad, ['alta','media','baja'], true)) { $where[] = 'r.prioridad = :pr'; $params[':pr'] = $fPrioridad; }
        $baseFrom = ' FROM requerimientos r INNER JOIN empresas e ON e.id = r.empresa_id LEFT JOIN usuarios u ON u.id = r.creado_por';
        $whereSql = !empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '';
        $total = 0; $totalPages = 1;
        try { $stC = $db->prepare('SELECT COUNT(*)' . $baseFrom . $whereSql); $stC->execute($params); $total = (int)$stC->fetchColumn(); } catch (Throwable $e) { $total = 0; }
        $totalPages = max(1, (int)ceil($total / $perPage));
        if ($page > $totalPages) { $page = $totalPages; $offset = ($page - 1) * $perPage; }
        $sql = 'SELECT r.id, r.titulo, r.prioridad, r.estado, r.fecha_ingreso, r.fecha_estimada, r.fecha_limite, e.nombre AS empresa_nombre, u.nombre AS creador_nombre, u.avatar AS creador_avatar' . $baseFrom . $whereSql . ' ORDER BY r.id DESC LIMIT :limit OFFSET :offset';
        $reqs = [];
        try {
          $st = $db->prepare($sql);
          foreach ($params as $k=>$v){ $st->bindValue($k, $v, is_int($v)?PDO::PARAM_INT:PDO::PARAM_STR); }
          $st->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
          $st->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
          $st->execute();
          $reqs = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $reqs = []; }
      ?>
<section class="deep-ui-card p-0 overflow-hidden">
  <div class="px-4 py-3 md:p-6 border-b border-[var(--border)] flex flex-col md:flex-row md:items-center md:justify-between gap-2">
    <h2 class="text-lg md:text-xl font-semibold">Requerimientos Ingresados</h2>
    <div class="md:ml-auto flex items-center gap-2">
      <button type="button" id="toggle-filtros" class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Filtrar</button>
    </div>
  </div>

  <div class="px-4 md:px-6 pb-4">
    <form id="filtros-form" method="get" class="deep-ui-card p-3 grid grid-cols-1 md:grid-cols-[1fr_auto_auto_auto] gap-2 mt-2 hidden">
      <input type="hidden" name="tab" value="ver" />
      <input type="text" name="q" value="<?= htmlspecialchars($qTerm, ENT_QUOTES, 'UTF-8') ?>" placeholder="Buscar por título o descripción" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full" />
      <select name="estado" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full md:w-auto">
        <option value="">Estado</option>
        <?php foreach(['pendiente'=>'Pendiente','en_proceso'=>'En proceso','completado'=>'Completado'] as $k=>$v): ?>
          <option value="<?= $k ?>" <?= $fEstado===$k?'selected':'' ?>><?= $v ?></option>
        <?php endforeach; ?>
      </select>
      <select name="prioridad" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full md:w-auto">
        <option value="">Prioridad</option>
        <?php foreach(['alta'=>'Alta','media'=>'Media','baja'=>'Baja'] as $k=>$v): ?>
          <option value="<?= $k ?>" <?= $fPrioridad===$k?'selected':'' ?>><?= $v ?></option>
        <?php endforeach; ?>
      </select>
      <div class="flex gap-2">
        <button class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Aplicar</button>
        <a href="?tab=ver" class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Limpiar</a>
      </div>
    </form>
  </div>

  <div class="p-4 overflow-x-auto">
    <table class="hidden md:table min-w-full text-sm">
      <thead class="text-left text-[var(--text-muted)]">
        <tr>
          <th class="py-2 pr-3">ID</th>
          <th class="py-2 pr-3">Título</th>
          <th class="py-2 pr-3">Empresa</th>
          <th class="py-2 pr-3">Prioridad</th>
          <th class="py-2 pr-3">Ingresado</th>
          <th class="py-2 pr-3">Creado por</th>
          <th class="py-2 pr-3">Estado</th>
          <th class="py-2 pr-3 text-right">Acciones</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($reqs as $r): ?>
          <?php
            $prioClass = 'badge-prioridad-baja';
            if ($r['prioridad']==='alta') $prioClass = 'badge-prioridad-alta';
            elseif ($r['prioridad']==='media') $prioClass = 'badge-prioridad-media';
            $estadoLabel = $r['estado']==='en_proceso' ? 'En proceso' : ucfirst(str_replace('_',' ',$r['estado']));
            $estadoClass = 'badge-pendiente';
            if ($r['estado']==='en_proceso') $estadoClass = 'badge-en-proceso';
            elseif ($r['estado']==='completado') $estadoClass = 'badge-completado';
          ?>
          <tr class="border-t border-[var(--border)] hover:bg-[var(--accent)] transition-colors">
            <td class="py-3 pr-3">#<?= (int)$r['id'] ?></td>
            <td class="py-3 pr-3 font-medium title-cell">
              <a class="hover:underline block truncate" 
                 href="?tab=detalle&id=<?= (int)$r['id'] ?>" 
                 title="<?= htmlspecialchars((string)$r['titulo'], ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars((string)$r['titulo'], ENT_QUOTES, 'UTF-8') ?>
              </a>
            </td>
            <td class="py-3 pr-3 truncate max-w-[220px]"><?= htmlspecialchars((string)$r['empresa_nombre'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="py-3 pr-3"><span class="badge <?= $prioClass ?>"><?= htmlspecialchars(ucfirst((string)$r['prioridad']), ENT_QUOTES, 'UTF-8') ?></span></td>
            <td class="py-3 pr-3 text-xs text-[var(--text-muted)]"><?= htmlspecialchars((string)$r['fecha_ingreso'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="py-3 pr-3">
              <div class="flex items-center gap-2">
                <?php if (!empty($r['creador_avatar'])): ?>
                  <img src="<?= htmlspecialchars((string)$r['creador_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$r['creador_nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-6 h-6 rounded-full object-cover" />
                <?php else: ?>
                  <div class="w-6 h-6 bg-[var(--accent)] rounded-full flex items-center justify-center">
                    <span class="text-xs font-medium text-[var(--text-muted)]"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$r['creador_nombre'] ?? '', 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                  </div>
                <?php endif; ?>
                <span class="text-sm truncate max-w-[120px]"><?= htmlspecialchars((string)($r['creador_nombre'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
              </div>
            </td>
            <td class="py-3 pr-3">
              <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
                <?php if ($r['estado'] === 'completado'): ?>
                  <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                  </svg>
                <?php endif; ?>
                <?= htmlspecialchars($estadoLabel, ENT_QUOTES, 'UTF-8') ?>
              </span>
            </td>
            <td class="py-3 pr-3 text-right whitespace-nowrap">
              <a href="?tab=detalle&id=<?= (int)$r['id'] ?>" class="btn-action-ver px-3 py-1.5 rounded-lg text-sm inline-block">Ver</a>
              <a href="?tab=editar&id=<?= (int)$r['id'] ?>" class="btn-action-editar px-3 py-1.5 rounded-lg text-sm inline-block ml-2">Editar</a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <div class="md:hidden grid grid-cols-1 gap-4">
      <?php foreach ($reqs as $r): ?>
        <?php
          $prioClass = 'badge-gray';
          if ($r['prioridad']==='alta') $prioClass = 'badge-red';
          elseif ($r['prioridad']==='media') $prioClass = 'badge-primary';
          $estadoLabel = $r['estado']==='en_proceso' ? 'En proceso' : ucfirst(str_replace('_',' ',$r['estado']));
          $estadoClass = 'badge-pendiente';
          if ($r['estado']==='en_proceso') $estadoClass = 'badge-en-proceso';
          elseif ($r['estado']==='completado') $estadoClass = 'badge-completado';
        ?>
        <div class="deep-ui-card p-3">
          <div class="flex items-center gap-2">
            <div class="font-medium truncate flex-1 min-w-0" title="<?= htmlspecialchars((string)$r['titulo'], ENT_QUOTES, 'UTF-8') ?>">
              #<?= (int)$r['id'] ?> · <?= htmlspecialchars((string)$r['titulo'], ENT_QUOTES, 'UTF-8') ?>
            </div>
            <span class="ml-auto badge <?= $prioClass ?> flex-shrink-0"><?= htmlspecialchars(ucfirst((string)$r['prioridad']), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <div class="text-xs text-[var(--text-muted)] truncate mt-1"><?= htmlspecialchars((string)$r['empresa_nombre'], ENT_QUOTES, 'UTF-8') ?></div>
          <div class="text-xs mt-1">Estado: <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
            <?php if ($r['estado'] === 'completado'): ?>
              <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
              </svg>
            <?php endif; ?>
            <?= htmlspecialchars($estadoLabel, ENT_QUOTES, 'UTF-8') ?>
          </span></div>
          <div class="text-[10px] text-[var(--text-muted)] mt-1">Ingresado: <?= htmlspecialchars((string)$r['fecha_ingreso'], ENT_QUOTES, 'UTF-8') ?></div>
          <div class="mt-1 flex items-center gap-2 text-sm">
            <span class="text-[var(--text-muted)]">Creado por:</span>
            <div class="flex items-center gap-2">
              <?php if (!empty($r['creador_avatar'])): ?>
                <img src="<?= htmlspecialchars((string)$r['creador_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$r['creador_nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 rounded-full object-cover" />
              <?php else: ?>
                <div class="w-5 h-5 bg-[var(--accent)] rounded-full flex items-center justify-center">
                  <span class="text-xs font-medium text-[var(--text-muted)]"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$r['creador_nombre'] ?? '', 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
              <?php endif; ?>
              <span class="truncate max-w-[140px]"><?= htmlspecialchars((string)($r['creador_nombre'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
          </div>
          <div class="mt-2 flex gap-2">
            <a href="?tab=detalle&id=<?= (int)$r['id'] ?>" class="btn-action-ver px-3 py-1.5 rounded-lg w-full text-center text-sm">Ver</a>
            <a href="?tab=editar&id=<?= (int)$r['id'] ?>" class="btn-action-editar px-3 py-1.5 rounded-lg w-full text-center text-sm">Editar</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php
    $qs = $_GET; unset($qs['page']);
    $baseUrl = 'requerimientos.php?tab=ver' . (empty($qs) ? '' : ('&' . http_build_query($qs)));
    $window = 2; $start = max(1, $page - $window); $end = min($totalPages, $page + $window);
  ?>
  <div class="px-4 md:px-6 pb-6">
    <div class="flex items-center justify-between gap-2">
      <div class="text-xs text-[var(--text-muted)]">Mostrando <?= count($reqs) ?> de <?= (int)$total ?> requerimientos</div>
      <div class="flex items-center gap-1">
        <?php if ($page > 1): ?>
          <a class="deep-ui-button px-3 py-1.5 rounded-lg" href="<?= $baseUrl ?>&page=<?= $page-1 ?>">Anterior</a>
        <?php else: ?>
          <span class="deep-ui-button px-3 py-1.5 rounded-lg opacity-50 cursor-not-allowed">Anterior</span>
        <?php endif; ?>
        <?php for ($p=$start; $p<=$end; $p++): ?>
          <?php if ($p === $page): ?>
            <span class="deep-ui-button px-3 py-1.5 rounded-lg bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)]"><?= $p ?></span>
          <?php else: ?>
            <a class="deep-ui-button px-3 py-1.5 rounded-lg" href="<?= $baseUrl ?>&page=<?= $p ?>"><?= $p ?></a>
          <?php endif; ?>
        <?php endfor; ?>
        <?php if ($page < $totalPages): ?>
          <a class="deep-ui-button px-3 py-1.5 rounded-lg" href="<?= $baseUrl ?>&page=<?= $page+1 ?>">Siguiente</a>
        <?php else: ?>
          <span class="deep-ui-button px-3 py-1.5 rounded-lg opacity-50 cursor-not-allowed">Siguiente</span>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- Modal crear empresa -->
<div id="modal-create-empresa" class="hidden">
  <div class="confirm-overlay"></div>
  <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
    <div class="deep-ui-card w-full max-w-2xl p-4 relative">
      <button id="create-empresa-close" class="absolute top-3 right-3 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
      <h3 class="text-lg font-semibold mb-3">Crear empresa</h3>
      <form id="create-empresa-form" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <input type="hidden" name="__action" value="create_company_json" />
        <div class="sm:col-span-2">
          <label class="block text-sm mb-1">Nombre</label>
          <input name="nombre" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
        </div>
        <div class="sm:col-span-2">
          <label class="block text-sm mb-1">Razón social</label>
          <input name="razon_social" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
        </div>
        <div>
          <label class="block text-sm mb-1">RUT</label>
          <input name="rut" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
        </div>
        <div>
          <label class="block text-sm mb-1">Giro</label>
          <input name="giro" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
        </div>
        <div class="sm:col-span-2">
          <label class="block text-sm mb-1">Dirección</label>
          <input name="direccion" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
        </div>
        <div>
          <label class="block text-sm mb-1">Teléfono</label>
          <input name="telefono" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
        </div>
        <div>
          <label class="block text-sm mb-1">Email de contacto</label>
          <input type="email" name="email_contacto" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
        </div>
        <div class="sm:col-span-2 flex justify-end gap-2 mt-2">
          <button type="button" id="create-empresa-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
          <button class="deep-ui-button px-4 py-2 rounded-xl" id="create-empresa-submit" type="submit">Crear</button>
        </div>
      </form>
    </div>
  </div>
</div>
</main>


  <!-- Modal confirmar eliminación requerimiento -->
  <div id="modal-delete-req" class="hidden">
    <div class="confirm-overlay"></div>
    <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
      <div class="deep-ui-card w-full max-w-md p-6 relative">
        <div class="text-center">
          <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-red-100 mb-4">
            <svg class="h-6 w-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
            </svg>
          </div>
          <h3 class="text-lg font-medium text-[var(--text)] mb-2">¿Eliminar requerimiento?</h3>
          <p class="text-sm text-[var(--text-muted)] mb-6">
            Esta acción eliminará permanentemente el requerimiento <strong id="delete-req-title"></strong> y sus archivos asociados. No se puede deshacer.
          </p>
          <div class="flex gap-3 justify-center">
            <button type="button" id="delete-req-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
            <button type="button" id="delete-req-confirm" class="deep-ui-button px-4 py-2 rounded-xl bg-red-50 text-red-600 ring-1 ring-red-200 hover:bg-red-100">Eliminar</button>
          </div>
        </div>
      </div>
    </div>
  </div>

    <!-- Loading overlay when submitting create requerimiento -->
    <div id="loading-overlay" class="hidden">
      <div class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
        <div class="deep-ui-card p-6 text-center min-w-[280px]">
          <div class="flex justify-center mb-4">
            <svg viewBox="25 25 50 50" class="w-12 h-12">
              <circle r="20" cy="50" cx="50"></circle>
            </svg>
          </div>
          <div id="loading-title" class="text-xl font-semibold mb-1">Ingresando requerimiento...</div>
          <div id="loading-sub" class="text-sm text-[var(--text-muted)]">Por favor espera</div>
          <div id="loading-icon" class="mt-3 text-2xl" aria-hidden="true" style="display:none">✅</div>
        </div>
      </div>
    </div>

    <script>
      (function(){
        // Toggle filtros en listado
        const toggleBtn = document.getElementById('toggle-filtros');
        const filtrosForm = document.getElementById('filtros-form');
        if (toggleBtn && filtrosForm) {
          toggleBtn.addEventListener('click', function(){ filtrosForm.classList.toggle('hidden'); });
        }

        // Notyf helper
        function toast(type, msg){ try { const n = new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }}); if (type==='error') n.error(msg); else n.success(msg); } catch(_) {} }

        // Empresa select + RUT auto (crear y editar)
        const empresaSel = document.getElementById('empresa_id');
        const empresaRut = document.getElementById('empresa_rut');
        const empresaSelEdit = document.getElementById('empresa_id_edit');
        const empresaRutEdit = document.getElementById('empresa_rut_edit');
        const modal = document.getElementById('modal-create-empresa');
        const mClose = document.getElementById('create-empresa-close');
        const mCancel = document.getElementById('create-empresa-cancel');
        const mForm = document.getElementById('create-empresa-form');
        function openModal(){ modal.classList.remove('hidden'); }
        function closeModal(){ modal.classList.add('hidden'); }
        if (empresaSel && empresaRut){
          empresaSel.addEventListener('change', function(){
            const val = this.value;
            if (val === '__create__') { this.value = ''; openModal(); return; }
            const opt = this.options[this.selectedIndex];
            const rut = opt ? opt.getAttribute('data-rut') || '' : '';
            empresaRut.value = rut;
          });
        }
        if (empresaSelEdit && empresaRutEdit){
          // Prefill from selected option on load
          setTimeout(function(){ try { const opt = empresaSelEdit.options[empresaSelEdit.selectedIndex]; if (opt) empresaRutEdit.value = opt.getAttribute('data-rut') || empresaRutEdit.value || ''; } catch(_) {} }, 0);
          empresaSelEdit.addEventListener('change', function(){ const opt = this.options[this.selectedIndex]; empresaRutEdit.value = opt ? (opt.getAttribute('data-rut') || '') : ''; });
        }
        if (mClose) mClose.addEventListener('click', closeModal);
        if (mCancel) mCancel.addEventListener('click', closeModal);
        if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });
        if (mForm){
          mForm.addEventListener('submit', async function(e){
            e.preventDefault();
            const formData = new FormData(mForm);
            try {
              const resp = await fetch('requerimientos/create.php', { method: 'POST', body: formData });
              const data = await resp.json();
              if (data && data.ok && data.empresa){
                // agregar opción y seleccionar
                const opt = document.createElement('option');
                opt.value = String(data.empresa.id);
                opt.textContent = data.empresa.nombre;
                opt.setAttribute('data-rut', data.empresa.rut || '');
                // insertar antes de la opción crear
                const createOpt = Array.from(empresaSel.options).find(o=>o.value==='__create__');
                if (createOpt) empresaSel.insertBefore(opt, createOpt); else empresaSel.appendChild(opt);
                empresaSel.value = String(data.empresa.id);
                empresaRut.value = data.empresa.rut || '';
                toast('success', 'Empresa creada.');
                closeModal();
                mForm.reset();
              } else {
                toast('error', (data && data.error) ? data.error : 'No se pudo crear.');
              }
            } catch(err){ toast('error', 'Error de red al crear la empresa.'); }
          });
        }

        // Leaflet mapa - crear (toggle + geocoding)
        const latEl = document.getElementById('lat');
        const lngEl = document.getElementById('lng');
        const toggleMapCreate = null;
        const mapCreateWrapper = document.getElementById('map-create-wrapper');
        const mapEl = document.getElementById('map');
        const geocodeCreate = document.getElementById('geocode-create');
        const geocodeCreateWrap = document.getElementById('geocode-create-wrap');
        const geocodeCreateBtn = document.getElementById('geocode-create-btn');
        let mapCreate = null; let markerCreate = null; let geocodeTimeout = null;
        function ensureCreateMap(){
          if (mapCreate || !mapEl || !window.L) return;
          mapCreate = L.map('map');
          const defaultLatLng = [-33.4489, -70.6693];
          mapCreate.setView(defaultLatLng, 12);
          L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(mapCreate);
          mapCreate.on('click', function(ev){ setMarkerCreate(ev.latlng.lat, ev.latlng.lng); });
          if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(function(pos){ mapCreate.setView([pos.coords.latitude, pos.coords.longitude], 14); }, function(){}, { enableHighAccuracy: true, timeout: 2000 });
          }
        }
        async function setMarkerCreate(lat, lng){
          if (markerCreate) { markerCreate.setLatLng([lat, lng]); }
          else {
            markerCreate = L.marker([lat, lng], { draggable: true }).addTo(mapCreate);
            markerCreate.on('dragend', async function(ev){
              const p = ev.target.getLatLng();
              latEl.value = p.lat.toFixed(6); lngEl.value = p.lng.toFixed(6);
              const r = await reverseGeocode(p.lat, p.lng);
              const ge = document.getElementById('geocode-create');
              if (ge && r) { ge.value = conciseName(r) || ge.value; }
            });
          }
          latEl.value = Number(lat).toFixed(6); lngEl.value = Number(lng).toFixed(6);
          // Update search box with address for the chosen point
          try {
            const r = await reverseGeocode(lat, lng);
            const ge = document.getElementById('geocode-create');
            if (ge && r) { ge.value = conciseName(r) || ge.value; }
          } catch(_) {}
        }
        if (mapCreateWrapper && geocodeCreateWrap && geocodeCreateBtn){
          geocodeCreateBtn.addEventListener('click', function(){
            if (mapCreateWrapper.classList.contains('hidden')){
              mapCreateWrapper.classList.remove('hidden');
              ensureCreateMap(); setTimeout(()=>{ mapCreate?.invalidateSize(); }, 50);
            }
          });
        }
        // Geocoding helpers (Nominatim)
        async function nominatimSearch(query, limit){
          const resp = await fetch('requerimientos/api.php?__action=geocode&q=' + encodeURIComponent(query) + '&limit=' + encodeURIComponent(limit || 8));
          if (!resp.ok) return [];
          const data = await resp.json();
          return Array.isArray(data) ? data : [];
        }

        // Formato de dirección concisa
        function conciseName(place){
          try{
            const a = place.address || {};
            const line1 = [a.road, a.house_number].filter(Boolean).join(' ');
            const city = a.city || a.town || a.village || a.county || '';
            const state = a.state || '';
            const parts = [line1 || (place.name || ''), city, state].filter(Boolean);
            let txt = parts.join(', ');
            if (!txt) txt = place.display_name || '';
            return txt;
          } catch(_){ return place.display_name || ''; }
        }

        // Autocomplete helper (Nominatim)
        function setupGeocodeAutocomplete(inputEl, onPick){
          if (!inputEl) return;
          let timeout = null; let activeIndex = -1; let items = [];
          const list = document.createElement('div');
          list.className = 'deep-ui-card p-1 hidden max-h-64 overflow-auto absolute left-0 right-0 z-[2000]';
          // Ensure parent can contain absolutely positioned dropdown
          if (inputEl.parentElement) {
            // Position dropdown just under the input without covering it
            inputEl.parentElement.classList.add('relative');
            list.style.top = (inputEl.offsetHeight + 6) + 'px';
            inputEl.parentElement.appendChild(list);
          }
          else { inputEl.parentNode.insertBefore(list, inputEl.nextSibling); }
          function clearList(){ list.innerHTML = ''; list.classList.add('hidden'); activeIndex = -1; items = []; }
          function renderList(results){
            list.innerHTML = '';
            if (!results.length){ const emp = document.createElement('div'); emp.className='px-2 py-1 text-sm text-[var(--text-muted)]'; emp.textContent='Sin resultados'; list.appendChild(emp); list.classList.remove('hidden'); return; }
            results.forEach((r, idx)=>{
              const btn = document.createElement('button');
              btn.type = 'button';
              btn.className = 'w-full text-left px-2 py-1 rounded hover:bg-[var(--accent)]';
              btn.textContent = conciseName(r);
              btn.addEventListener('click', ()=>{ onPick(r); clearList(); });
              list.appendChild(btn);
            });
            list.classList.toggle('hidden', results.length===0);
          }
          inputEl.addEventListener('input', function(){
            const q = this.value.trim();
            if (timeout) clearTimeout(timeout);
            if (q.length < 3) { clearList(); return; }
            timeout = setTimeout(async ()=>{
              try{
                items = await nominatimSearch(q, 8);
                renderList(items);
              } catch(_){ clearList(); }
            }, 300);
          });
          inputEl.addEventListener('keydown', function(e){
            if (list.classList.contains('hidden')) return;
            if (e.key === 'ArrowDown'){ e.preventDefault(); activeIndex = Math.min(activeIndex+1, list.children.length-1); highlight(); }
            else if (e.key === 'ArrowUp'){ e.preventDefault(); activeIndex = Math.max(activeIndex-1, 0); highlight(); }
            else if (e.key === 'Enter'){ if (activeIndex>=0 && items[activeIndex]) { e.preventDefault(); onPick(items[activeIndex]); clearList(); } }
            else if (e.key === 'Escape'){ clearList(); }
          });
          document.addEventListener('click', function(ev){ if (ev.target!==inputEl && !list.contains(ev.target)) clearList(); });
          function highlight(){ Array.from(list.children).forEach((el,i)=>{ el.classList.toggle('bg-[var(--accent)]', i===activeIndex); }); if (list.children[activeIndex]) list.children[activeIndex].scrollIntoView({ block:'nearest' }); }
        }
        if (geocodeCreate){
          setupGeocodeAutocomplete(geocodeCreate, function(place){
            if (mapCreateWrapper.classList.contains('hidden')){
              mapCreateWrapper.classList.remove('hidden');
              ensureCreateMap(); setTimeout(()=>{ mapCreate?.invalidateSize(); }, 50);
            }
            ensureCreateMap();
            const lat = parseFloat(place.lat); const lon = parseFloat(place.lon);
            mapCreate.setView([lat, lon], 15);
            setMarkerCreate(lat, lon);
            geocodeCreate.value = conciseName(place) || geocodeCreate.value;
          });
          const triggerCreateSearch = async ()=>{
            const q = geocodeCreate.value.trim(); if (q.length < 3) return;
            if (mapCreateWrapper.classList.contains('hidden')){
              mapCreateWrapper.classList.remove('hidden');
              ensureCreateMap(); setTimeout(()=>{ mapCreate?.invalidateSize(); }, 50);
            }
            try{
              const data = await nominatimSearch(q, 1);
              if (Array.isArray(data) && data[0]){
                const lat = parseFloat(data[0].lat); const lon = parseFloat(data[0].lon);
                ensureCreateMap(); mapCreate.setView([lat, lon], 15); setMarkerCreate(lat, lon);
              }
            } catch(_){ }
          };
          if (geocodeCreateBtn){ geocodeCreateBtn.addEventListener('click', triggerCreateSearch); }
          geocodeCreate.addEventListener('keydown', function(e){ if (e.key==='Enter'){ e.preventDefault(); triggerCreateSearch(); } });
        }

        async function reverseGeocode(lat, lng){
          try{
            const resp = await fetch('requerimientos/api.php?__action=reverse&lat=' + encodeURIComponent(lat) + '&lng=' + encodeURIComponent(lng));
            if (!resp.ok) return null;
            return await resp.json();
          } catch(_){ return null; }
        }
        // (Eliminada la versión duplicada sin actualizar el buscador)

        // Entrada manual crear: URL Google Maps o "lat,lng"
        const rawCreate = document.getElementById('location-create-raw');
        const rawCreateApply = document.getElementById('location-create-apply');
        const createFromFields = document.getElementById('location-create-from-fields');
        function parseLatLngFromText(txt){
          if (!txt) return null;
          // Try coordinate pair: "lat, lng"
          const m = txt.trim().match(/(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)/);
          if (m) { return { lat: parseFloat(m[1]), lng: parseFloat(m[2]) }; }
          // Try Google Maps URL with @lat,lng
          const m2 = txt.match(/@(-?\d+\.\d+),(-?\d+\.\d+)/);
          if (m2) { return { lat: parseFloat(m2[1]), lng: parseFloat(m2[2]) }; }
          return null;
        }
        if (rawCreate && rawCreateApply){
          rawCreateApply.addEventListener('click', function(){
            const coords = parseLatLngFromText(rawCreate.value);
            if (!coords) return;
            ensureCreateMap();
            mapCreate.setView([coords.lat, coords.lng], 15);
            setMarkerCreate(coords.lat, coords.lng);
          });
        }
        if (createFromFields){
          createFromFields.addEventListener('click', function(){
            const la = parseFloat(latEl.value); const ln = parseFloat(lngEl.value);
            if (!isFinite(la) || !isFinite(ln)) return;
            ensureCreateMap();
            mapCreate.setView([la, ln], 15);
            setMarkerCreate(la, ln);
          });
        }

        // Picker de responsables (chips + búsqueda) - reusa <select multiple> oculto
        function buildResponsablePicker(wrapperId, selectId){
          const wrapper = document.getElementById(wrapperId);
          const hiddenSelect = document.getElementById(selectId);
          if (!wrapper || !hiddenSelect) return;
          // Data fuente
          const all = Array.from(hiddenSelect.options)
            .filter(o=>o.value !== '')
            .map(o=>({ id:o.value, name:o.textContent, selected:o.selected }));
          // UI
          const container = document.createElement('div');
          container.className = 'deep-ui-card p-2';
          container.setAttribute('data-rp', 'container');
          const chips = document.createElement('div');
          chips.className = 'flex flex-wrap gap-2';
          // Render chips
          function syncHidden(){
            const selectedIds = new Set(Array.from(chips.querySelectorAll('[data-id]')).map(el=>el.getAttribute('data-id')));
            Array.from(hiddenSelect.options).forEach(o=>{ o.selected = selectedIds.has(o.value); });
          }
          function renderChips(){
            chips.innerHTML = '';
            Array.from(hiddenSelect.options).forEach(o=>{
              if (o.value && o.selected){
                const tag = document.createElement('span');
                tag.className = 'badge badge-gray flex items-center gap-2';
                tag.setAttribute('data-id', o.value);
                tag.textContent = o.textContent;
                const x = document.createElement('button');
                x.type = 'button'; x.textContent = '×'; x.className = 'ml-1';
                x.addEventListener('click', function(){ o.selected = false; renderChips(); });
                tag.appendChild(x);
                chips.appendChild(tag);
              }
            });
          }
          container.appendChild(chips);
          wrapper.appendChild(container);
          // Eventos
          hiddenSelect.addEventListener('change', renderChips);
          renderChips();
          // Sincroniza al enviar
          const form = hiddenSelect.closest('form');
          if (form){ form.addEventListener('submit', syncHidden); }
        }

        // Inicializar pickers en crear/editar + selector rápido para sumar
        function enhancePickerWithSelect(wrapperId, selectId){
          buildResponsablePicker(wrapperId, selectId);
          const wrapper = document.getElementById(wrapperId);
          const hiddenSelect = document.getElementById(selectId);
          if (!wrapper || !hiddenSelect) return;
          const addWrap = document.createElement('div');
          addWrap.className = 'mt-2 grid grid-cols-1 sm:grid-cols-[1fr_auto] gap-2';
          const quickSelect = document.createElement('select');
          quickSelect.className = 'w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm';
          const def = document.createElement('option'); def.value=''; def.textContent='Seleccionar técnico...'; def.disabled = true; def.selected = true; quickSelect.appendChild(def);
          Array.from(hiddenSelect.options).forEach(o=>{ if (!o.value) return; const opt = document.createElement('option'); opt.value=o.value; opt.textContent=o.textContent; quickSelect.appendChild(opt); });
          const addBtn = document.createElement('button'); addBtn.type='button'; addBtn.className='deep-ui-button px-3 py-2 rounded-lg'; addBtn.textContent='Agregar';
          addBtn.addEventListener('click', function(){ const v = quickSelect.value; if (!v) return; const opt = Array.from(hiddenSelect.options).find(o=>o.value===v); if (opt){ opt.selected = true; hiddenSelect.dispatchEvent(new Event('change')); quickSelect.value=''; } });
          addWrap.appendChild(quickSelect); addWrap.appendChild(addBtn);
          // Asegurar orden: primero select, luego chips
          const chipsContainer = wrapper.querySelector('[data-rp="container"]');
          wrapper.innerHTML = '';
          wrapper.appendChild(addWrap);
          if (chipsContainer) wrapper.appendChild(chipsContainer);
        }
        enhancePickerWithSelect('resp-picker-create', 'select-tecnico');
        enhancePickerWithSelect('resp-picker-edit', 'select-tecnico-edit');

        // Previews de archivos con validación (igual que ordenes_trabajo.php)
        function setupFilePreview(inputId, outId){
          const inp = document.getElementById(inputId);
          const out = document.getElementById(outId);
          if (!inp || !out) return;
          
          const counterId = inputId.replace('-input', '-counter');
          const counterEl = document.getElementById(counterId);
          const countSpan = document.getElementById(counterId.replace('-counter', '-count'));
          
          if (!window._fileBuffers) window._fileBuffers = {};
          if (!window._fileBuffers[inputId]) window._fileBuffers[inputId] = [];
          
          const MAX_FILES = 5;
          const MAX_SIZE = 10 * 1024 * 1024; // 10MB en bytes
          const isDoc = /documentos/i.test(inputId);
          const isEditImageInput = inputId === 'imagenes-input-edit';
          const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
          const ALLOWED_DOC_TYPES = [
            'application/pdf',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain',
            'text/csv',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation'
          ];
          const ALLOWED_DOC_EXT = ['pdf','doc','docx','xls','xlsx','ppt','pptx','txt','csv'];
          
          function updateCounter(){
            const count = window._fileBuffers[inputId].length;
            if (counterEl && countSpan) {
              countSpan.textContent = count;
              if (count > 0) {
                counterEl.style.display = 'block';
                if (count >= MAX_FILES) {
                  counterEl.classList.add('text-orange-600');
                } else {
                  counterEl.classList.remove('text-orange-600');
                }
              } else {
                counterEl.style.display = 'none';
              }
            }
          }
          
          function formatFileSize(bytes) {
            if (bytes === 0) return '0 Bytes';
            const k = 1024;
            const sizes = ['Bytes', 'KB', 'MB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
          }
          
          function render(){
            out.innerHTML = '';
            const files = window._fileBuffers[inputId];
            updateCounter();
            if (!files.length) return;
            
            files.forEach((file, index)=>{
                const wrap = document.createElement('div');
              if (isDoc) {
                // Vista de documento: fila con icono, nombre y tamaño
                wrap.className = 'flex items-center gap-3 p-2 rounded-lg border border-[var(--border)] bg-[var(--card)]';
                const icon = document.createElement('svg'); icon.setAttribute('viewBox','0 0 24 24'); icon.className='w-5 h-5 text-[var(--text-muted)]'; icon.innerHTML='<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />'; icon.setAttribute('fill','none'); icon.setAttribute('stroke','currentColor');
                const name = document.createElement('span'); name.className='text-sm text-[var(--text)] truncate'; name.textContent = file.name;
                const size = document.createElement('span'); size.className='ml-auto text-xs text-[var(--text-muted)]'; size.textContent = formatFileSize(file.size);
                const btn = document.createElement('button'); btn.type='button'; btn.className='ml-2 bg-red-500 text-white rounded px-2 py-0.5 text-xs'; btn.textContent='×';
                btn.addEventListener('click', function(){
                  const arr = window._fileBuffers[inputId];
                  arr.splice(index, 1);
                  const dt = new DataTransfer();
                  arr.forEach(f=>dt.items.add(f));
                  inp.files = dt.files;
                  render();
                });
                wrap.appendChild(icon); wrap.appendChild(name); wrap.appendChild(size); wrap.appendChild(btn);
                out.appendChild(wrap);
              } else {
                // Vista de imagen: miniatura
                const reader = new FileReader();
                reader.onload = function(e){
                  wrap.className = 'relative rounded-xl overflow-hidden border border-[var(--border)] bg-[var(--card)] group';
                  const a = document.createElement('a'); a.href = e.target.result; a.target = '_blank'; a.className='block';
                  const img = document.createElement('img'); img.src = e.target.result; img.alt = file.name; img.className = 'w-full aspect-square object-cover'; a.appendChild(img);
                  const sizeDiv = document.createElement('div'); sizeDiv.className = 'absolute bottom-1 left-1 bg-black/70 text-white text-[9px] px-1.5 py-0.5 rounded'; sizeDiv.textContent = formatFileSize(file.size);
                  const btn = document.createElement('button'); btn.type='button'; btn.className='absolute top-1 right-1 bg-red-500 text-white rounded-full w-6 h-6 text-xs flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity hover:bg-red-600'; btn.innerHTML='<svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>';
                  btn.addEventListener('click', function(){
                    const arr = window._fileBuffers[inputId];
                    arr.splice(index, 1);
                    const dt = new DataTransfer();
                    arr.forEach(f=>dt.items.add(f));
                    inp.files = dt.files;
                    render();
                  });
                  wrap.appendChild(a); wrap.appendChild(sizeDiv); wrap.appendChild(btn); out.appendChild(wrap);
              };
              reader.readAsDataURL(file);
              }
            });
          }
          
          function getExistingImageCount(){
            try {
              const grid = document.getElementById('imagenes-actuales-grid');
              if (!grid) return 0;
              // Solo cuenta los elementos visibles que no han sido retirados del DOM
              return grid.querySelectorAll('[data-adjunto-item]').length;
            } catch(_) { return 0; }
          }
          
          inp.addEventListener('change', function(){
            const current = window._fileBuffers[inputId];
            const incoming = Array.from(inp.files || []);
            const errors = [];
            
            // Validar cada archivo
            const validFiles = incoming.filter(file => {
              // Validar tipo
              if (isDoc) {
                const ext = (file.name.split('.').pop() || '').toLowerCase();
                const typeOk = ALLOWED_DOC_TYPES.includes(file.type) || ALLOWED_DOC_EXT.includes(ext);
                if (!typeOk) {
                  errors.push(`${file.name}: formato no válido (solo PDF, DOC, DOCX, XLS, XLSX, PPT, PPTX, TXT, CSV)`);
                  return false;
                }
              } else {
                if (!ALLOWED_IMAGE_TYPES.includes(file.type)) {
                errors.push(`${file.name}: formato no válido (solo JPG, PNG, WEBP)`);
                return false;
                }
              }
              
              // Validar tamaño
              if (file.size > MAX_SIZE) {
                errors.push(`${file.name}: supera el tamaño máximo de 10 MB (${formatFileSize(file.size)})`);
                return false;
              }
              
              return true;
            });
            
            // Validar cantidad total (para imágenes considerar las ya existentes en el requerimiento)
            if (!isDoc) {
              let existing = 0;
              if (isEditImageInput) {
                existing = getExistingImageCount();
              }
              const totalIfAdded = existing + current.length + validFiles.length;
              if (totalIfAdded > MAX_FILES) {
                const allowed = Math.max(0, MAX_FILES - existing - current.length);
              if (allowed > 0) {
                toast('error', `Solo puedes agregar ${allowed} imagen(es) más. Máximo ${MAX_FILES} imágenes.`);
                window._fileBuffers[inputId] = current.concat(validFiles.slice(0, allowed));
              } else {
                toast('error', `Ya alcanzaste el límite de ${MAX_FILES} imágenes.`);
                  window._fileBuffers[inputId] = current; // No agregar ninguna
              }
            } else {
                window._fileBuffers[inputId] = current.concat(validFiles);
              }
            } else {
              // Documentos: sin límite de cantidad
              window._fileBuffers[inputId] = current.concat(validFiles);
            }
            
            // Mostrar errores si hay
            if (errors.length > 0) {
              errors.forEach(err => toast('error', err));
            }
            
            // Actualizar el input file para reflejar solo los archivos permitidos
            const dt = new DataTransfer();
            window._fileBuffers[inputId].forEach(f=>dt.items.add(f));
            inp.files = dt.files;
            render();
          });
          
          render();
        }
        setupFilePreview('imagenes-input', 'imagenes-preview');
        setupFilePreview('documentos-input', 'documentos-preview');
        setupFilePreview('imagenes-input-edit', 'imagenes-preview-edit');
        setupFilePreview('documentos-input-edit', 'documentos-preview-edit');

        // Variable global para prevenir envíos duplicados
        let isSubmittingReq = false;
        
        // Resetear estado de envío al cargar la página
        window.addEventListener('load', function() {
          isSubmittingReq = false;
        });

        // Validación cliente en crear requerimiento (solo adjuntos son opcionales)
        const createForm = document.getElementById('req-form');
        if (createForm) {
          createForm.addEventListener('submit', function(e){
            // Always prevent default to control timing
            e.preventDefault();
            
            // Prevenir envío si ya se está procesando
            if (isSubmittingReq) {
              return;
            }
            
            const empresa = document.getElementById('empresa_id');
            const titulo = createForm.querySelector('input[name="titulo"]');
            const descripcion = createForm.querySelector('textarea[name="descripcion"]');
            const fEstimada = createForm.querySelector('input[name="fecha_estimada"]');
            const fLimite = createForm.querySelector('input[name="fecha_limite"]');
            const lat = document.getElementById('lat');
            const lng = document.getElementById('lng');
            const responsablesSel = document.getElementById('select-tecnico');

            const errors = [];
            if (!empresa || !empresa.value) errors.push('empresa');
            if (!titulo || !titulo.value.trim()) errors.push('título');
            if (!descripcion || !descripcion.value.trim()) errors.push('descripción');
            if (!fEstimada || !fEstimada.value) errors.push('fecha estimada');
            if (!fLimite || !fLimite.value) errors.push('fecha límite');
            if (!lat || !lng || !lat.value || !lng.value) errors.push('ubicación');
            let responsablesCount = 0;
            if (responsablesSel) {
              responsablesCount = Array.from(responsablesSel.options).filter(o=>o.selected).length;
            }
            if (responsablesCount === 0) errors.push('técnicos');

            if (errors.length) {
              toast('error', 'Completa los campos obligatorios: ' + errors.join(', ') + '.');
              return;
            }
            
            // Marcar como enviando
            isSubmittingReq = true;
            console.log('Iniciando procesamiento del formulario...');
            
            // Show loading overlay and disable submit button to avoid double submit
            const overlay = document.getElementById('loading-overlay');
            if (overlay) overlay.classList.remove('hidden');
            const submitBtn = createForm.querySelector('button[type="submit"], button:not([type])');
            if (submitBtn) {
              submitBtn.setAttribute('disabled', 'disabled');
            }

            // Convertir imágenes seleccionadas a base64 y adjuntar como campo oculto (igual que órdenes de trabajo)
            const createInputId = 'imagenes-input';
            const fileInput = document.getElementById(createInputId);
            const files = window._fileBuffers && window._fileBuffers[createInputId] ? window._fileBuffers[createInputId] : [];
            
            if (files.length > 0) {
              // Mostrar feedback de procesamiento de imágenes
              const title = document.getElementById('loading-title');
              const sub = document.getElementById('loading-sub');
              if (title) title.textContent = 'Procesando imágenes...';
              if (sub) sub.textContent = `${files.length} imagen(es) - Por favor espera`;
              
              const readers = files.map(file => new Promise(resolve => { 
                const r = new FileReader(); 
                r.onload = () => resolve(r.result); 
                r.readAsDataURL(file); 
              }));
              
              Promise.all(readers).then(list => {
                // Cambiar mensaje a "Registrando..."
                const title = document.getElementById('loading-title');
                const sub = document.getElementById('loading-sub');
                if (title) title.textContent = 'Registrando requerimiento...';
                if (sub) sub.textContent = 'Por favor espera';
                if (list && list.length) {
                  let hidden = createForm.querySelector('input[name="imagenes_base64"]');
                  if (!hidden) { hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'imagenes_base64'; createForm.appendChild(hidden); }
                  hidden.value = JSON.stringify(list);
                }
                // Deshabilitar el input file para que no se envíe
                if (fileInput) fileInput.disabled = true;
                // Use native submit to avoid triggering this handler again
                console.log('Enviando formulario con imágenes...');
                setTimeout(function(){ 
                  console.log('Ejecutando submit...');
                  HTMLFormElement.prototype.submit.call(createForm); 
                }, 800);
              }).catch(function(){ 
                if (fileInput) fileInput.disabled = true;
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(createForm); }, 800); 
              });
            } else {
              // Si no hay imágenes, enviar directamente
              console.log('Enviando formulario sin imágenes...');
              if (fileInput) fileInput.disabled = true;
              setTimeout(function(){ 
                console.log('Ejecutando submit sin imágenes...');
                HTMLFormElement.prototype.submit.call(createForm); 
              }, 800);
            }
          });
        }

        // Edit overlay and base64 submit for imágenes
        const editForm = document.getElementById('req-edit-form');
        if (editForm) {
          editForm.addEventListener('submit', function(e){
            e.preventDefault();
            
            // Prevenir envío si ya se está procesando
            if (isSubmittingReq) {
              return;
            }
            
            // Marcar como enviando
            isSubmittingReq = true;
            
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Actualizando requerimiento...';
              if (sub) sub.textContent = 'Por favor espera';
              if (icon) icon.style.display = 'none';
            }
            const submitBtn = editForm.querySelector('button[type="submit"], button:not([type])');
            if (submitBtn) submitBtn.setAttribute('disabled', 'disabled');

            // Leer imágenes nuevas como base64 y adjuntar al formulario (igual que órdenes de trabajo)
            const editInputId = 'imagenes-input-edit';
            const fileInputEdit = document.getElementById(editInputId);
            const files = window._fileBuffers && window._fileBuffers[editInputId] ? window._fileBuffers[editInputId] : [];
            
            if (files.length > 0) {
              // Mostrar feedback de procesamiento de imágenes
              if (title) title.textContent = 'Procesando imágenes...';
              if (sub) sub.textContent = `${files.length} imagen(es) - Por favor espera`;
              
              const readers = files.map(file => new Promise(resolve => { 
                const r = new FileReader(); 
                r.onload = () => resolve(r.result); 
                r.readAsDataURL(file); 
              }));
              
              Promise.all(readers).then(list => {
                // Cambiar mensaje a "Actualizando..."
                if (title) title.textContent = 'Actualizando requerimiento...';
                if (sub) sub.textContent = 'Por favor espera';
                if (list && list.length) {
                  let hidden = editForm.querySelector('input[name="imagenes_base64"]');
                  if (!hidden) { hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'imagenes_base64'; editForm.appendChild(hidden); }
                  hidden.value = JSON.stringify(list);
                }
                // Deshabilitar el input file para que no se envíe
                if (fileInputEdit) fileInputEdit.disabled = true;
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(editForm); }, 800);
              }).catch(function(){ 
                if (fileInputEdit) fileInputEdit.disabled = true;
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(editForm); }, 800); 
              });
            } else {
              // Si no hay imágenes, enviar directamente
              if (fileInputEdit) fileInputEdit.disabled = true;
              setTimeout(function(){ HTMLFormElement.prototype.submit.call(editForm); }, 800);
            }
          });
        }
        // If redirected after create/update, show success in overlay briefly
        (function(){
          const params = new URLSearchParams(window.location.search);
          if (params.get('created') === '1'){
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Requerimiento ingresado correctamente';
              if (sub) sub.textContent = 'Redirigiendo al detalle...';
              if (icon) icon.style.display = '';
              // Ocultar spinner y mostrar ícono de éxito
              const spinner = overlay.querySelector('svg');
              if (spinner) spinner.style.display = 'none';
              setTimeout(function(){
                overlay.classList.add('hidden');
                // Clean the URL removing created=1
                const clean = new URL(window.location.href);
                clean.searchParams.delete('created');
                window.history.replaceState({}, '', clean.toString());
                // Restaurar spinner para próximos usos
                if (spinner) spinner.style.display = '';
              }, 1800);
            }
          }
          if (params.get('updated') === '1'){
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Requerimiento actualizado correctamente';
              if (sub) sub.textContent = 'Cambios guardados';
              if (icon) icon.style.display = '';
              // Ocultar spinner y mostrar ícono de éxito
              const spinner = overlay.querySelector('svg');
              if (spinner) spinner.style.display = 'none';
              setTimeout(function(){
                overlay.classList.add('hidden');
                const clean = new URL(window.location.href);
                clean.searchParams.delete('updated');
                window.history.replaceState({}, '', clean.toString());
                // Restaurar spinner para próximos usos
                if (spinner) spinner.style.display = '';
              }, 1800);
            }
          }
          if (params.get('deleted') === '1'){
            try { new Notyf({ duration: 1800, ripple:false, position:{x:'right',y:'bottom'} }).success('Requerimiento eliminado'); } catch(_){ }
            const clean = new URL(window.location.href); clean.searchParams.delete('deleted'); window.history.replaceState({}, '', clean.toString());
          }
        })();

        // Menú de acciones para móvil en requerimientos
        const actionsMenuBtnReq = document.getElementById('actions-menu-btn-req');
        const actionsMenuReq = document.getElementById('actions-menu-req');
        
        if (actionsMenuBtnReq && actionsMenuReq) {
          actionsMenuBtnReq.addEventListener('click', function(e) {
            e.stopPropagation();
            actionsMenuReq.classList.toggle('hidden');
          });
          
          // Cerrar menú al hacer clic fuera
          document.addEventListener('click', function(e) {
            if (!actionsMenuBtnReq.contains(e.target) && !actionsMenuReq.contains(e.target)) {
              actionsMenuReq.classList.add('hidden');
            }
          });
          
          // Cerrar menú al hacer clic en una opción
          actionsMenuReq.addEventListener('click', function() {
            actionsMenuReq.classList.add('hidden');
          });
        }

        // Eliminar requerimiento UI
        window.confirmDeleteReq = function(id, titulo){
          const modal = document.getElementById('modal-delete-req');
          const t = document.getElementById('delete-req-title');
          if (modal && t){ t.textContent = titulo; modal.classList.remove('hidden'); }
          window._reqToDelete = id;
        };
        (function(){
          const modal = document.getElementById('modal-delete-req');
          const cancelBtn = document.getElementById('delete-req-cancel');
          const confirmBtn = document.getElementById('delete-req-confirm');
          function close(){ if (modal) modal.classList.add('hidden'); window._reqToDelete = null; }
          if (cancelBtn) cancelBtn.addEventListener('click', close);
          if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) close(); });
          if (confirmBtn) confirmBtn.addEventListener('click', async function(){
            const id = window._reqToDelete; if (!id) return;
            close(); // Cerrar modal primero
            // Overlay de cargando
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){ overlay.classList.remove('hidden'); title.textContent='Eliminando requerimiento...'; if (sub) sub.textContent='Por favor espera'; if (icon) icon.style.display='none'; const sp=overlay.querySelector('svg'); if (sp) sp.style.display=''; }
            try {
              const fd = new FormData(); fd.append('__action','delete_requerimiento'); fd.append('id', String(id)); fd.append('__ajax','1');
              const resp = await fetch('requerimientos/delete.php', { method:'POST', body: fd, headers: { 'X-Requested-With':'XMLHttpRequest' } });
              const j = await resp.json();
              if (j && j.ok){
                if (title){ title.textContent='Requerimiento eliminado'; if (sub) sub.textContent='Actualizando...'; if (icon) icon.style.display=''; const sp=overlay.querySelector('svg'); if (sp) sp.style.display='none'; }
                setTimeout(()=>{ window.location.href='requerimientos.php?tab=ver&deleted=1'; }, 900);
              } else {
                if (overlay) overlay.classList.add('hidden');
                try { new Notyf({ duration: 2200, ripple:false, position:{x:'right',y:'bottom'} }).error('No se pudo eliminar'); } catch(_){ }
              }
            } catch(_){ if (overlay) overlay.classList.add('hidden'); }
          });
        })();
      })();
    </script>
  </body>
</html>