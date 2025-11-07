<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

require_once __DIR__ . '/config/database.php';

$msg = '';
$isDebug = (isset($_GET['debug']) && $_GET['debug'] === '1');
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'ver';

// Conexión
try { 
    $db = (new Database())->getConnection(); 
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); 
} catch (Throwable $e) { 
    die('Error de conexión.'); 
}

// Endpoint AJAX: crear empresa rápida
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
    
    if ($nombre === '' || $rut === '' || $email === '') { 
        echo json_encode(['ok'=>false,'error'=>'Nombre, RUT y correo son obligatorios.']); 
        exit; 
    }
    
    try {
        $sql = 'INSERT INTO empresas (nombre, razon_social, rut, giro, direccion, telefono, email_contacto, estado, fecha_creacion) VALUES (:n,:rs,:rut,:g,:d,:t,:e,:es,NOW())';
        $db->prepare($sql)->execute([':n'=>$nombre, ':rs'=>$razon, ':rut'=>$rut, ':g'=>$giro, ':d'=>$direccion, ':t'=>$telefono, ':e'=>$email, ':es'=>$estado]);
        $id = (int)$db->lastInsertId();
        echo json_encode(['ok'=>true,'empresa'=>['id'=>$id,'nombre'=>$nombre,'rut'=>$rut]]); 
        exit;
    } catch (Throwable $e) {
        echo json_encode(['ok'=>false,'error'=>'No se pudo crear la empresa.']); 
        exit;
    }
}

// Crear orden de trabajo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__action'] ?? '') === 'create_orden_trabajo') {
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
    
    $errors = [];
    if ($empresaId <= 0) { $errors[] = 'La empresa es obligatoria.'; }
    if ($fechaTrabajo === '') { $errors[] = 'La fecha de trabajo es obligatoria.'; }
    if ($direccion === '') { $errors[] = 'La dirección es obligatoria.'; }
    if ($codigoTrabajo === '') { $errors[] = 'El código de trabajo es obligatorio.'; }
    
    if (!empty($errors)) {
        $msg = 'Completa todos los campos obligatorios.';
        $tab = 'ingresar';
    } else {
        try {
            $db->beginTransaction();
            
            // Obtener siguiente número de orden de forma segura sin tabla de secuencia
            $stmt = $db->query('SELECT MAX(numero_orden) FROM ordenes_trabajo');
            $ultimoNumero = (int)($stmt->fetchColumn() ?? 0);
            if ($ultimoNumero < 999) { $ultimoNumero = 999; }
            $nuevoNumero = $ultimoNumero + 1;
            
            // Insertar orden de trabajo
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
            
            // Manejar materiales
            if (!empty($_POST['materiales']) && is_array($_POST['materiales'])) {
                $insM = $db->prepare('INSERT INTO orden_trabajo_materiales (orden_trabajo_id, material_id, material_personalizado, cantidad, unidad) VALUES (:ot,:mid,:mp,:cant,:un)');
                foreach ($_POST['materiales'] as $material) {
                    $rawMaterialId = isset($material['material_id']) ? (string)$material['material_id'] : '';
                    if ($rawMaterialId !== '' && $rawMaterialId !== '__custom__') {
                        $materialId = (int)$rawMaterialId;
                        $materialPersonalizado = null;
                    } else {
                        $materialId = null;
                        $materialPersonalizado = trim((string)($material['material_personalizado'] ?? ''));
                    }
                    $cantidad = (float)($material['cantidad'] ?? 0);
                    $unidad = (string)($material['unidad'] ?? 'unidad');
                    if ($unidad === '') { $unidad = 'unidad'; }
                    
                    if ($cantidad > 0 && ($materialId > 0 || $materialPersonalizado !== '')) {
                        $insM->execute([
                            ':ot'=>$ordenId,
                            ':mid'=>$materialId,
                            ':mp'=>$materialPersonalizado,
                            ':cant'=>$cantidad,
                            ':un'=>$unidad
                        ]);
                        // Descontar inventario si es un material del catálogo
                        if ($materialId > 0) {
                            try {
                                // Asegurar fila en inventario
                                $db->prepare('INSERT IGNORE INTO inventario (material_id, stock) VALUES (:m, 0)')->execute([':m'=>$materialId]);
                                // Registrar movimiento de salida
                                $db->prepare('INSERT INTO inventario_movimientos (material_id, cantidad, tipo, referencia) VALUES (:m, :c, "out", :r)')
                                   ->execute([':m'=>$materialId, ':c'=>$cantidad, ':r'=>'OT#'.$ordenId]);
                                // Actualizar stock
                                $db->prepare('UPDATE inventario SET stock = stock - :c WHERE material_id = :m')->execute([':c'=>$cantidad, ':m'=>$materialId]);
                            } catch (Throwable $ie) { /* opcional: log */ }
                        }
                    }
                }
            }
            
            // Manejo de imágenes
            $uploadBase = __DIR__ . '/assets/uploads';  
            $imgDir = $uploadBase . '/ordenes_trabajo';
            if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
            $insI = $db->prepare('INSERT INTO orden_trabajo_imagenes (orden_trabajo_id, ruta, nombre_original) VALUES (:ot,:r,:n)');
            
            // Procesar imágenes en base64 (compatible con todos los dispositivos)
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
                        $destName = 'ot_' . $ordenId . '_' . time() . '_' . $idx . '.' . $ext;
                        $destAbs = $imgDir . '/' . $destName;
                        if (@file_put_contents($destAbs, $bin) !== false) {
                            $rel = 'assets/uploads/ordenes_trabajo/' . $destName;
                            $insI->execute([':ot'=>$ordenId, ':r'=>$rel, ':n'=>$destName]);
                        }
                        $idx++;
                    }
                }
            }
            
            // Guardar técnicos que trabajaron
            if (!empty($tecnicosTrabajaron)) {
                $insT = $db->prepare('INSERT INTO orden_trabajo_tecnicos (orden_trabajo_id, tecnico_id) VALUES (:ot, :tid)');
                foreach ($tecnicosTrabajaron as $tecnicoId) {
                    if ($tecnicoId > 0) {
                        $insT->execute([':ot' => $ordenId, ':tid' => $tecnicoId]);
                    }
                }
            }
            
            // Si la orden se crea como completada y está asociada a un requerimiento, actualizar el requerimiento
            if ($estado === 'completada' && $requerimientoId > 0) {
                try {
                    $stmtReq = $db->prepare('UPDATE requerimientos SET estado = "completado" WHERE id = :req_id');
                    $stmtReq->execute([':req_id' => $requerimientoId]);
                } catch (Throwable $e) {
                    // Log error but don't fail the main creation
                    error_log('Error updating requerimiento status on creation: ' . $e->getMessage());
                }
            }

            $db->commit();
            header('Location: ordenes_trabajo.php?tab=detalle&id=' . $ordenId . '&created=1');
            exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            error_log('Error creando orden de trabajo: ' . $e->getMessage());
            $msg = $isDebug ? ('No se pudo crear la orden de trabajo. Detalle: ' . $e->getMessage()) : 'No se pudo crear la orden de trabajo.';
            $tab = 'ingresar';
        }
    }
}

// Eliminar orden de trabajo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__action'] ?? '') === 'delete_orden_trabajo') {
    $ordenId = (int)($_POST['id'] ?? 0);
    
    if ($ordenId <= 0) {
        $msg = 'ID de orden inválido.';
        $tab = 'ver';
    } else {
        try {
            $db->beginTransaction();
            
            // Obtener información de la orden para eliminar archivos
            $stmt = $db->prepare('SELECT id FROM ordenes_trabajo WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $ordenId]);
            $orden = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$orden) {
                $msg = 'La orden de trabajo no existe.';
                $tab = 'ver';
            } else {
                // Eliminar imágenes asociadas
                $stmt = $db->prepare('SELECT ruta FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id');
                $stmt->execute([':id' => $ordenId]);
                $imagenes = $stmt->fetchAll(PDO::FETCH_COLUMN);
                
                foreach ($imagenes as $ruta) {
                    $archivoCompleto = __DIR__ . '/' . $ruta;
                    if (file_exists($archivoCompleto)) {
                        @unlink($archivoCompleto);
                    }
                }
                
                // Eliminar registros de la base de datos
                $db->prepare('DELETE FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id')->execute([':id' => $ordenId]);
                $db->prepare('DELETE FROM orden_trabajo_tecnicos WHERE orden_trabajo_id = :id')->execute([':id' => $ordenId]);
                $db->prepare('DELETE FROM orden_trabajo_materiales WHERE orden_trabajo_id = :id')->execute([':id' => $ordenId]);
                $db->prepare('DELETE FROM ordenes_trabajo WHERE id = :id')->execute([':id' => $ordenId]);
                
                $db->commit();
                $msg = 'Orden de trabajo eliminada correctamente.';
                $tab = 'ver';
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            error_log('Error eliminando orden de trabajo: ' . $e->getMessage());
            $msg = 'No se pudo eliminar la orden de trabajo.';
            $tab = 'ver';
        }
    }
}

// Actualizar orden de trabajo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__action'] ?? '') === 'update_orden_trabajo') {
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
    
    $errors = [];
    if ($ordenId <= 0) { $errors[] = 'ID de orden inválido.'; }
    if ($empresaId <= 0) { $errors[] = 'La empresa es obligatoria.'; }
    if ($fechaTrabajo === '') { $errors[] = 'La fecha de trabajo es obligatoria.'; }
    if ($direccion === '') { $errors[] = 'La dirección es obligatoria.'; }
    
    if (!empty($errors)) {
        $msg = 'Completa todos los campos obligatorios.';
        $tab = 'editar';
        $_GET['id'] = (string)$ordenId;
    } else {
        try {
            $db->beginTransaction();
            
            // Actualizar orden de trabajo
            $stmt = $db->prepare('UPDATE ordenes_trabajo SET empresa_id=:emp, fecha_trabajo=:fecha, direccion_implementacion=:di, estado=:est, codigo_trabajo=:ct, requerimiento_id=:req, contacto=:con, telefono=:tel, observaciones=:obs, nombre_tecnico=:nt, nombre_cliente=:nc, firma_tecnico=:firma_tec, firma_cliente=:firma_cli WHERE id=:id');
            $stmt->execute([
                ':emp' => $empresaId,
                ':fecha' => $fechaTrabajo,
                ':di' => $direccion,
                ':est' => $estado,
                ':ct' => $codigoTrabajo,
                ':req' => $requerimientoId > 0 ? $requerimientoId : null,
                ':con' => $contacto,
                ':tel' => $telefono,
                ':obs' => $observaciones,
                ':nt' => $nombreTecnico,
                ':nc' => $nombreCliente,
                ':firma_tec' => $firmaTecnico,
                ':firma_cli' => $firmaCliente,
                ':id' => $ordenId
            ]);
            
            // Actualizar técnicos que trabajaron
            // Primero eliminar técnicos actuales
            $db->prepare('DELETE FROM orden_trabajo_tecnicos WHERE orden_trabajo_id = :id')->execute([':id' => $ordenId]);
            
            // Luego insertar los nuevos técnicos
            if (!empty($tecnicosTrabajaron)) {
                $insT = $db->prepare('INSERT INTO orden_trabajo_tecnicos (orden_trabajo_id, tecnico_id) VALUES (:ot, :tid)');
                foreach ($tecnicosTrabajaron as $tecnicoId) {
                    if ($tecnicoId > 0) {
                        $insT->execute([':ot' => $ordenId, ':tid' => $tecnicoId]);
                    }
                }
            }
            
            // Actualizar materiales
            // Primero eliminar materiales actuales
            $db->prepare('DELETE FROM orden_trabajo_materiales WHERE orden_trabajo_id = :id')->execute([':id' => $ordenId]);
            
            // Luego insertar los nuevos materiales
            if (!empty($_POST['materiales']) && is_array($_POST['materiales'])) {
                $insM = $db->prepare('INSERT INTO orden_trabajo_materiales (orden_trabajo_id, material_id, material_personalizado, cantidad, unidad) VALUES (:ot,:mid,:mp,:cant,:un)');
                foreach ($_POST['materiales'] as $material) {
                    $rawMaterialId = isset($material['material_id']) ? (string)$material['material_id'] : '';
                    if ($rawMaterialId !== '' && $rawMaterialId !== '__custom__') {
                        $materialId = (int)$rawMaterialId;
                        $materialPersonalizado = null;
                    } else {
                        $materialId = null;
                        $materialPersonalizado = trim((string)($material['material_personalizado'] ?? ''));
                    }
                    $cantidad = (float)($material['cantidad'] ?? 0);
                    $unidad = (string)($material['unidad'] ?? 'unidad');
                    if ($unidad === '') { $unidad = 'unidad'; }
                    
                    if ($cantidad > 0 && ($materialId > 0 || $materialPersonalizado !== '')) {
                        $insM->execute([
                            ':ot'=>$ordenId,
                            ':mid'=>$materialId,
                            ':mp'=>$materialPersonalizado,
                            ':cant'=>$cantidad,
                            ':un'=>$unidad
                        ]);
                        // Descontar inventario si es un material del catálogo
                        if ($materialId > 0) {
                            try {
                                // Asegurar fila en inventario
                                $db->prepare('INSERT IGNORE INTO inventario (material_id, stock) VALUES (:m, 0)')->execute([':m'=>$materialId]);
                                // Registrar movimiento de salida
                                $db->prepare('INSERT INTO inventario_movimientos (material_id, cantidad, tipo, referencia) VALUES (:m, :c, "out", :r)')
                                   ->execute([':m'=>$materialId, ':c'=>$cantidad, ':r'=>'OT#'.$ordenId]);
                                // Actualizar stock
                                $db->prepare('UPDATE inventario SET stock = stock - :c WHERE material_id = :m')->execute([':c'=>$cantidad, ':m'=>$materialId]);
                            } catch (Throwable $ie) { /* opcional: log */ }
                        }
                    }
                }
            }
            
            // Manejo de eliminación de imágenes
            $imagenesEliminar = trim((string)($_POST['imagenes_eliminar'] ?? ''));
            if ($imagenesEliminar !== '') {
                $rutasEliminar = explode(',', $imagenesEliminar);
                foreach ($rutasEliminar as $ruta) {
                    $ruta = trim($ruta);
                    if ($ruta !== '') {
                        // Eliminar de la base de datos
                        $db->prepare('DELETE FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id AND ruta = :ruta')->execute([':id' => $ordenId, ':ruta' => $ruta]);
                        
                        // Eliminar archivo físico
                        $archivoCompleto = __DIR__ . '/' . $ruta;
                        if (file_exists($archivoCompleto)) {
                            @unlink($archivoCompleto);
                        }
                    }
                }
            }
            
            // Manejo de imágenes adicionales
            $uploadBase = __DIR__ . '/assets/uploads';
            $imgDir = $uploadBase . '/ordenes_trabajo';
            if (!is_dir($imgDir)) { @mkdir($imgDir, 0755, true); }
            $insI = $db->prepare('INSERT INTO orden_trabajo_imagenes (orden_trabajo_id, ruta, nombre_original) VALUES (:ot,:r,:n)');
            
            // Procesar imágenes en base64 agregadas en edición (compatible con todos los dispositivos)
            $rawImgs = (string)($_POST['imagenes_base64'] ?? '');
            if ($rawImgs !== '') {
                $imgs = json_decode($rawImgs, true);
                if (is_array($imgs)) {
                    $idx = 0;
                    foreach ($imgs as $dataUrl) {
                        if (!is_string($dataUrl) || $dataUrl === '') continue;
                        if (preg_match('#^data:(image\/(png|jpeg|jpg|webp));base64,(.+)$#i', $dataUrl, $m)) {
                            $ext = strtolower($m[2]);
                            if ($ext === 'jpeg') $ext = 'jpg';
                            $b64 = $m[3];
                        } else {
                            $ext = 'png';
                            $b64 = $dataUrl;
                        }
                        $bin = base64_decode($b64, true);
                        if ($bin === false) continue;
                        $destName = 'ot_' . $ordenId . '_' . time() . '_' . $idx . '.' . $ext;
                        $destAbs = $imgDir . '/' . $destName;
                        if (@file_put_contents($destAbs, $bin) !== false) {
                            $rel = 'assets/uploads/ordenes_trabajo/' . $destName;
                            $insI->execute([':ot'=>$ordenId, ':r'=>$rel, ':n'=>$destName]);
                        }
                        $idx++;
                    }
                }
            }
            
            // Si se marcó como completada, obtener el requerimiento asociado y actualizarlo
            if ($estado === 'completada' && $requerimientoId > 0) {
                $stmtUpdateReq = $db->prepare('UPDATE requerimientos SET estado = "completado" WHERE id = :req_id');
                $stmtUpdateReq->execute([':req_id' => $requerimientoId]);
            }
            
            $db->commit();
            header('Location: ordenes_trabajo.php?tab=detalle&id=' . $ordenId . '&updated=1');
            exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            $msg = 'No se pudo actualizar la orden de trabajo.';
            $tab = 'editar';
            $_GET['id'] = (string)$ordenId;
        }
    }
}

// Datos para selects
$empresas = [];
$requerimientos = [];
$materiales = [];
$usuarios = [];
try {
    $q = $db->query('SELECT id, nombre, rut FROM empresas ORDER BY nombre ASC');
    $empresas = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $empresas = []; }

try {
    $q = $db->query('SELECT id, nombre FROM usuarios ORDER BY nombre ASC');
    $usuarios = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $usuarios = []; }

try {
    $q = $db->query('SELECT id, titulo, empresa_id FROM requerimientos WHERE estado != "completado" ORDER BY id DESC');
    $requerimientos = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $requerimientos = []; }

try {
    $q = $db->query('SELECT m.id, m.nombre, m.unidad, COALESCE(i.stock, 0) AS stock FROM materiales m LEFT JOIN inventario i ON i.material_id = m.id WHERE m.activo = 1 ORDER BY m.nombre ASC');
    $materiales = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $materiales = []; }
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Órdenes de Trabajo</title>
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
      .confirm-overlay { position: fixed; inset: 0; background: rgba(8,12,22,0.6); backdrop-filter: blur(4px); z-index: 9999; }
      #map { height: 320px; border-radius: 12px; overflow: hidden; }
      @media (max-width: 480px) { #map { height: 260px; } }
      /* Dark/readability adjustments */
      .deep-ui-card { border: 1px solid var(--border); }
      input, select, textarea { color: var(--text); border: 1px solid var(--border); }
      input::placeholder, textarea::placeholder { color: var(--text-muted); opacity: 1; }
      .badge { border: 1px solid var(--border); }
      .stock-info { color: var(--text-muted); }
      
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
      
      /* Badge Completada - Estilo sobrio con color primario sutil */
      .badge-completada {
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
      
      /* Row highlight without bright green background */
      .row-complete { background: var(--accent); border: 1px solid rgba(48,196,125,0.45); border-radius: 12px; }
      .dark .row-complete { background: rgba(48,196,125,0.08); }
      .row-complete .material-added-badge { display: inline-flex !important; }
      .signature-pad { 
        border: 2px dashed #ccc; 
        border-radius: 8px; 
        cursor: crosshair;
        touch-action: none;
        background: white !important;
        position: relative;
      }
      .dark .signature-pad {
        background: white !important;
        border-color: #4b5563;
      }
      .signature-pad.active { 
        border-color: #3034ff; 
        box-shadow: 0 0 0 3px rgba(48, 52, 255, 0.1);
      }
      .signature-pad:hover {
        border-color: #3034ff;
      }
      .signature-pad:focus {
        outline: none;
        border-color: #3034ff;
        box-shadow: 0 0 0 3px rgba(48, 52, 255, 0.1);
      }
      @media (max-width: 768px) {
        .signature-pad {
          min-height: 120px;
        }
      }
      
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
              $pageTitle = 'Órdenes de Trabajo';
              $pageSub = 'Gestiona las órdenes de trabajo del sistema.';
              if ($tab === 'ingresar') { $pageTitle = 'Nueva Orden de Trabajo'; $pageSub = 'Completa el formulario para registrar una nueva orden de trabajo.'; }
              elseif ($tab === 'detalle') { $pageTitle = 'Detalle de Orden de Trabajo'; $pageSub = 'Visualiza la información de la orden de trabajo.'; }
              elseif ($tab === 'editar') { $pageTitle = 'Editar Orden de Trabajo'; $pageSub = 'Modifica los datos de la orden de trabajo.'; }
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
                Nueva Orden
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
        <form id="ot-form" action="ordenes_trabajo/create.php" method="post" enctype="multipart/form-data" class="space-y-6">
          <input type="hidden" name="__action" value="create_orden_trabajo" />

          <!-- Información básica -->
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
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

          <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            <div>
              <label class="block text-sm mb-1">Fecha de Trabajo</label>
            <div>
              <input type="date" name="fecha_trabajo" value="<?= date('Y-m-d') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
            </div>
            </div>
            <div>
              <label class="block text-sm mb-1">Estado</label>
              <div class="relative">
                <select name="estado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                  <option value="pendiente">Pendiente</option>
                  <option value="en_proceso">En Proceso</option>
                  <option value="completada">Completada</option>
                </select>
              </div>
            </div>
            <div>
              <label class="block text-sm mb-1">Código de Trabajo</label>
              <div class="relative">
                <select name="codigo_trabajo" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required>
                  <option value="">Seleccione código...</option>
                  <option value="TP">TP</option>
                  <option value="TN">TN</option>
                  <option value="TI">TI</option>
                </select>
              </div>
            </div>
          </div>

          <div>
            <label class="block text-sm mb-1">Dirección de Implementación</label>
            <div class="relative">
              <span class="absolute left-3 top-1/2 -translate-y-1/2 text-[var(--text-muted)]">📍</span>
              <input name="direccion_implementacion" placeholder="Dirección donde se realizará el trabajo" class="w-full pl-10 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
            </div>
          </div>

          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <div>
              <label class="block text-sm mb-1">Requerimiento Asociado</label>
              <div class="relative">
                <select name="requerimiento_id" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                <option value="">Sin requerimiento asociado</option>
                <?php foreach ($requerimientos as $r): ?>
                  <option value="<?= (int)$r['id'] ?>">#<?= (int)$r['id'] ?> - <?= htmlspecialchars((string)$r['titulo'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div>
              <label class="block text-sm mb-1">Contacto</label>
              <div class="relative">
                <input name="contacto" placeholder="Nombre del contacto (opcional)" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
            </div>
          </div>

          <div>
            <label class="block text-sm mb-1">Teléfono</label>
            <div class="relative">
              <input type="tel" name="telefono" placeholder="Ej: 912345678 (solo números)" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm telefono-input" pattern="[0-9]*" inputmode="numeric" />
            </div>
          </div>

          <!-- Ubicación del técnico -->
          <div>
            <label class="block text-sm mb-2">Ubicación del Técnico</label>
            <div class="flex items-center gap-2 mb-2">
              <button type="button" id="detect-location" class="deep-ui-button px-4 py-2 rounded-xl flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"></path>
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"></path>
                </svg>
                Detectar Ubicación
              </button>
              <span id="location-status" class="text-sm text-[var(--text-muted)]">No detectada</span>
            </div>
            <input type="hidden" name="lat_tecnico" id="lat_tecnico" />
            <input type="hidden" name="lng_tecnico" id="lng_tecnico" />
          </div>

          <!-- Materiales -->
          <div>
            <label class="block text-sm mb-2">Materiales</label>
            <div class="text-xs text-[var(--text-muted)] mb-2">Seleccione un material, indique la cantidad y la unidad. Las filas completas se marcarán como "Agregado".</div>
            <div id="materiales-container" class="space-y-3">
              <div class="material-row grid grid-cols-1 md:grid-cols-4 gap-2 items-end rounded-xl p-2 relative">
                <span class="material-added-badge absolute -top-2 right-2 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-green-100 text-green-700 border border-green-200 text-[10px] shadow-sm" style="display:none;">
                  <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                  Agregado
                </span>
                <div>
                  <label class="block text-xs mb-1 text-[var(--text)]">Material</label>
                  <select name="materiales[0][material_id]" class="material-select w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="">Seleccionar material...</option>
                    <?php foreach ($materiales as $m): ?>
                      <option value="<?= (int)$m['id'] ?>" data-unidad="<?= htmlspecialchars($m['unidad'], ENT_QUOTES, 'UTF-8') ?>" data-stock="<?= (int)($m['stock'] ?? 0) ?>"><?= htmlspecialchars($m['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                    <option value="__custom__">+ Otro material</option>
                  </select>
                  <div class="text-[10px] text-[var(--text-muted)] mt-1 stock-info" style="display:none;">Stock disponible: <span data-role="stock-val">0</span></div>
                </div>
                <div class="custom-material hidden">
                  <label class="block text-xs mb-1 text-[var(--text)]">Material personalizado</label>
                  <input name="materiales[0][material_personalizado]" placeholder="Nombre del material" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                </div>
                <div>
                  <label class="block text-xs mb-1 text-[var(--text)]">Cantidad</label>
                  <input type="number" name="materiales[0][cantidad]" min="0" placeholder="Ej: 2" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                </div>
                <div>
                  <label class="block text-xs mb-1 text-[var(--text)]">Unidad</label>
                  <select name="materiales[0][unidad]" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="unidad">Unidad</option>
                    <option value="metros">Metros</option>
                    <option value="kg">Kilogramos</option>
                    <option value="litros">Litros</option>
                  </select>
                </div>
                <div class="md:col-span-4 flex justify-end">
                  <button type="button" class="remove-material deep-ui-button px-2 py-1 rounded text-sm">Eliminar</button>
                </div>
              </div>
            </div>
            <button type="button" id="add-material" class="deep-ui-button px-3 py-2 rounded-lg mt-2">+ Agregar Material</button>
          </div>

          <!-- Imágenes -->
          <div>
            <label class="block text-sm mb-2 font-medium">Imágenes del Trabajo</label>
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
            <div id="imagenes-preview" class="mt-3 grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-2"></div>
            <div id="imagenes-counter" class="text-xs text-[var(--text-muted)] mt-2" style="display:none;">
              <span id="imagenes-count">0</span> / 5 imágenes seleccionadas
            </div>
          </div>

          <!-- Firmas -->
          <!-- Técnicos que trabajaron -->
          <div>
            <label class="block text-sm mb-2">Técnicos que trabajaron en esta orden</label>
            <div id="tecnicos-picker" class="w-full"></div>
            <select id="select-tecnicos-ot" name="tecnicos_trabajaron[]" multiple class="hidden w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm min-h-[44px]">
              <?php foreach ($usuarios as $u): ?>
                <option value="<?= (int)$u['id'] ?>"><?= htmlspecialchars((string)$u['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
            <div class="text-xs text-[var(--text-muted)] mt-1">Selecciona los técnicos que participaron en esta orden de trabajo.</div>
          </div>

          <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div>
              <label class="block text-sm mb-2">Firma del Técnico</label>
              <input type="text" name="nombre_tecnico" placeholder="Nombre del técnico que firma" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm mb-2" />
              <canvas id="firma-tecnico" class="signature-pad w-full h-40 border-2 border-dashed border-gray-300 rounded-lg"></canvas>
              <input type="hidden" name="firma_tecnico" id="firma-tecnico-data" />
              <button type="button" id="clear-firma-tecnico" class="deep-ui-button px-3 py-1 rounded-lg mt-2 text-sm">Limpiar</button>
            </div>
            <div>
              <label class="block text-sm mb-2">Firma del Cliente</label>
              <input type="text" name="nombre_cliente" placeholder="Nombre del cliente que firma" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm mb-2" />
              <canvas id="firma-cliente" class="signature-pad w-full h-40 border-2 border-dashed border-gray-300 rounded-lg"></canvas>
              <input type="hidden" name="firma_cliente" id="firma-cliente-data" />
              <button type="button" id="clear-firma-cliente" class="deep-ui-button px-3 py-1 rounded-lg mt-2 text-sm">Limpiar</button>
            </div>
          </div>

          <!-- Observaciones -->
          <div>
            <label class="block text-sm mb-1">Observaciones</label>
            <textarea name="observaciones" rows="4" placeholder="Observaciones adicionales sobre el trabajo realizado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm"></textarea>
          </div>

          <div class="flex justify-end">
            <button type="submit" class="deep-ui-button px-6 py-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)]">Guardar Orden de Trabajo</button>
          </div>
        </form>
      </section>
      <?php elseif ($tab === 'editar'): ?>
      <?php
        $editId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $editDetalle = null;
        $editTecnicos = [];
        $editImagenes = [];
        $editMateriales = [];
        if ($editId > 0) {
          try {
            $st = $db->prepare('SELECT ot.*, e.nombre AS empresa_nombre, e.rut AS empresa_rut FROM ordenes_trabajo ot INNER JOIN empresas e ON e.id = ot.empresa_id WHERE ot.id = :id LIMIT 1');
            $st->execute([':id'=>$editId]);
            $editDetalle = $st->fetch(PDO::FETCH_ASSOC) ?: null;
          } catch (Throwable $e) { $editDetalle = null; }
          
          // Obtener técnicos actuales
          if ($editDetalle) {
            try {
              $st = $db->prepare('SELECT tecnico_id FROM orden_trabajo_tecnicos WHERE orden_trabajo_id = :id');
              $st->execute([':id'=>$editId]);
              $editTecnicos = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            } catch (Throwable $e) { $editTecnicos = []; }
            
            // Obtener imágenes existentes
            try {
              $st = $db->prepare('SELECT ruta, nombre_original FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id ORDER BY id DESC');
              $st->execute([':id'=>$editId]);
              $editImagenes = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $editImagenes = []; }
            
            // Obtener materiales existentes
            try {
              $st = $db->prepare('SELECT otm.*, m.nombre AS material_nombre FROM orden_trabajo_materiales otm LEFT JOIN materiales m ON m.id = otm.material_id WHERE otm.orden_trabajo_id = :id ORDER BY otm.id ASC');
              $st->execute([':id'=>$editId]);
              $editMateriales = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $editMateriales = []; }
          }
        }
      ?>
      <section class="deep-ui-card p-0 overflow-hidden">
        <div class="p-6 border-b border-[var(--border)] bg-gradient-to-r from-[var(--primary-bg)] to-[var(--accent)]">
          <div class="flex items-center justify-between gap-3 flex-wrap">
            <div>
              <h2 class="text-2xl font-bold text-[var(--text)] flex items-center gap-3">
                <svg class="w-6 h-6 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                </svg>
                Editar Orden de Trabajo #<?= (int)$editDetalle['numero_orden'] ?>
              </h2>
              <p class="text-[var(--text-muted)] mt-1">Actualiza los datos de la orden de trabajo.</p>
            </div>
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 w-full sm:w-auto mt-2 sm:mt-0 sm:ml-auto">
              <a href="?tab=detalle&id=<?= (int)$editDetalle['id'] ?>" class="deep-ui-button px-3 py-2 rounded-xl flex items-center gap-2 w-full sm:w-auto">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                </svg>
                Cancelar
              </a>
            </div>
          </div>
        </div>
        <div class="p-6">
          <?php if (!$editDetalle): ?>
            <div class="text-[var(--text-muted)]">No se encontró la orden de trabajo.</div>
          <?php else: ?>
            <form action="ordenes_trabajo/update.php" method="post" enctype="multipart/form-data" class="grid grid-cols-1 lg:grid-cols-2 gap-6">
              <input type="hidden" name="__action" value="update_orden_trabajo" />
              <input type="hidden" name="id" value="<?= (int)$editDetalle['id'] ?>" />
              <input type="hidden" name="imagenes_eliminar" id="imagenes-eliminar" value="" />

              <div class="lg:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label class="block text-sm mb-1">Empresa</label>
                  <select name="empresa_id" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required>
                    <option value="">Seleccione empresa...</option>
                    <?php foreach ($empresas as $e): ?>
                      <option value="<?= (int)$e['id'] ?>" <?= (int)$e['id']===(int)$editDetalle['empresa_id']?'selected':'' ?>><?= htmlspecialchars((string)$e['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="block text-sm mb-1">Fecha de trabajo</label>
                  <input type="date" name="fecha_trabajo" value="<?= htmlspecialchars((string)$editDetalle['fecha_trabajo'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
                </div>
              </div>

              <div class="lg:col-span-2">
                <label class="block text-sm mb-1">Dirección de implementación</label>
                <input name="direccion_implementacion" value="<?= htmlspecialchars((string)$editDetalle['direccion_implementacion'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Dirección donde se realizará el trabajo" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
              </div>

              <div>
                <label class="block text-sm mb-1">Estado</label>
                <select name="estado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                  <option value="pendiente" <?= $editDetalle['estado']==='pendiente'?'selected':'' ?>>Pendiente</option>
                  <option value="en_proceso" <?= $editDetalle['estado']==='en_proceso'?'selected':'' ?>>En proceso</option>
                  <option value="completada" <?= $editDetalle['estado']==='completada'?'selected':'' ?>>Completada</option>
                </select>
              </div>
              <div>
                <label class="block text-sm mb-1">Código de trabajo</label>
                <select name="codigo_trabajo" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                  <option value="TP" <?= $editDetalle['codigo_trabajo']==='TP'?'selected':'' ?>>TP</option>
                  <option value="TN" <?= $editDetalle['codigo_trabajo']==='TN'?'selected':'' ?>>TN</option>
                  <option value="TI" <?= $editDetalle['codigo_trabajo']==='TI'?'selected':'' ?>>TI</option>
                </select>
              </div>

              <div>
                <label class="block text-sm mb-1">Requerimiento asociado</label>
                <select name="requerimiento_id" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                  <option value="">Sin requerimiento</option>
                  <?php foreach ($requerimientos as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= (int)$r['id']===(int)$editDetalle['requerimiento_id']?'selected':'' ?>><?= htmlspecialchars((string)$r['titulo'], ENT_QUOTES, 'UTF-8') ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="lg:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label class="block text-sm mb-1">Contacto</label>
                  <input name="contacto" value="<?= htmlspecialchars((string)$editDetalle['contacto'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Nombre del contacto (opcional)" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                </div>
                <div>
                  <label class="block text-sm mb-1">Teléfono</label>
                  <input type="tel" name="telefono" value="<?= htmlspecialchars((string)$editDetalle['telefono'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Ej: 912345678 (solo números)" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm telefono-input" pattern="[0-9]*" inputmode="numeric" />
                </div>
              </div>

              <!-- Materiales -->
              <div class="lg:col-span-2">
                <label class="block text-sm mb-2">Materiales</label>
                <div class="text-xs text-[var(--text-muted)] mb-2">Seleccione un material, indique la cantidad y la unidad. Las filas completas se marcarán como "Agregado".</div>
                <div id="materiales-container-edit" class="space-y-3">
                  <?php if (!empty($editMateriales)): ?>
                    <?php foreach ($editMateriales as $index => $material): ?>
                      <div class="material-row grid grid-cols-1 md:grid-cols-4 gap-2 items-end rounded-xl p-2 relative row-complete">
                        <span class="material-added-badge absolute -top-2 right-2 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-green-100 text-green-700 border border-green-200 text-[10px] shadow-sm">
                          <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                          Agregado
                        </span>
                        <div>
                          <label class="block text-xs mb-1 text-[var(--text)]">Material</label>
                          <select name="materiales[<?= $index ?>][material_id]" class="material-select w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                            <option value="">Seleccionar material...</option>
                            <?php foreach ($materiales as $m): ?>
                              <option value="<?= (int)$m['id'] ?>" data-unidad="<?= htmlspecialchars($m['unidad'], ENT_QUOTES, 'UTF-8') ?>" data-stock="<?= (int)($m['stock'] ?? 0) ?>" <?= (int)$m['id']===(int)$material['material_id']?'selected':'' ?>><?= htmlspecialchars($m['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                            <option value="__custom__" <?= empty($material['material_id']) && !empty($material['material_personalizado'])?'selected':'' ?>>+ Otro material</option>
                          </select>
                          <div class="text-[10px] text-[var(--text-muted)] mt-1 stock-info" style="display:none;">Stock disponible: <span data-role="stock-val">0</span></div>
                        </div>
                        <div class="custom-material <?= empty($material['material_id']) && !empty($material['material_personalizado'])?'':'hidden' ?>">
                          <label class="block text-xs mb-1 text-[var(--text)]">Material personalizado</label>
                          <input name="materiales[<?= $index ?>][material_personalizado]" value="<?= htmlspecialchars((string)$material['material_personalizado'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Nombre del material" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                        </div>
                        <div>
                          <label class="block text-xs mb-1 text-[var(--text)]">Cantidad</label>
                          <input type="number" name="materiales[<?= $index ?>][cantidad]" value="<?= (float)$material['cantidad'] ?>" min="0" placeholder="Ej: 2" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                        </div>
                        <div>
                          <label class="block text-xs mb-1 text-[var(--text)]">Unidad</label>
                          <select name="materiales[<?= $index ?>][unidad]" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                            <option value="unidad" <?= $material['unidad']==='unidad'?'selected':'' ?>>Unidad</option>
                            <option value="metros" <?= $material['unidad']==='metros'?'selected':'' ?>>Metros</option>
                            <option value="kg" <?= $material['unidad']==='kg'?'selected':'' ?>>Kilogramos</option>
                            <option value="litros" <?= $material['unidad']==='litros'?'selected':'' ?>>Litros</option>
                          </select>
                        </div>
                        <div class="md:col-span-4 flex justify-end">
                          <button type="button" class="remove-material deep-ui-button px-2 py-1 rounded text-sm">Eliminar</button>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <!-- Fila inicial vacía si no hay materiales -->
                    <div class="material-row grid grid-cols-1 md:grid-cols-4 gap-2 items-end rounded-xl p-2 relative">
                      <span class="material-added-badge absolute -top-2 right-2 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-green-100 text-green-700 border border-green-200 text-[10px] shadow-sm" style="display:none;">
                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        Agregado
                      </span>
                      <div>
                        <label class="block text-xs mb-1 text-[var(--text)]">Material</label>
                        <select name="materiales[0][material_id]" class="material-select w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                          <option value="">Seleccionar material...</option>
                          <?php foreach ($materiales as $m): ?>
                            <option value="<?= (int)$m['id'] ?>" data-unidad="<?= htmlspecialchars($m['unidad'], ENT_QUOTES, 'UTF-8') ?>" data-stock="<?= (int)($m['stock'] ?? 0) ?>"><?= htmlspecialchars($m['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                          <?php endforeach; ?>
                          <option value="__custom__">+ Otro material</option>
                        </select>
                        <div class="text-[10px] text-[var(--text-muted)] mt-1 stock-info" style="display:none;">Stock disponible: <span data-role="stock-val">0</span></div>
                      </div>
                      <div class="custom-material hidden">
                        <label class="block text-xs mb-1 text-[var(--text)]">Material personalizado</label>
                        <input name="materiales[0][material_personalizado]" placeholder="Nombre del material" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                      </div>
                      <div>
                        <label class="block text-xs mb-1 text-[var(--text)]">Cantidad</label>
                        <input type="number" name="materiales[0][cantidad]" min="0" placeholder="Ej: 2" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                      </div>
                      <div>
                        <label class="block text-xs mb-1 text-[var(--text)]">Unidad</label>
                        <select name="materiales[0][unidad]" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                          <option value="unidad">Unidad</option>
                          <option value="metros">Metros</option>
                          <option value="kg">Kilogramos</option>
                          <option value="litros">Litros</option>
                        </select>
                      </div>
                      <div class="md:col-span-4 flex justify-end">
                        <button type="button" class="remove-material deep-ui-button px-2 py-1 rounded text-sm">Eliminar</button>
                      </div>
                    </div>
                  <?php endif; ?>
                </div>
                <button type="button" id="add-material-edit" class="deep-ui-button px-3 py-2 rounded-lg mt-2">+ Agregar Material</button>
              </div>

              <div class="lg:col-span-2">
                <label class="block text-sm mb-1">Observaciones</label>
                <textarea name="observaciones" rows="4" placeholder="Observaciones adicionales" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm"><?= htmlspecialchars((string)$editDetalle['observaciones'], ENT_QUOTES, 'UTF-8') ?></textarea>
              </div>

              <!-- Técnicos que trabajaron -->
              <div class="lg:col-span-2">
                <label class="block text-sm mb-2">Técnicos que trabajaron en esta orden</label>
                <div id="tecnicos-picker-edit" class="w-full"></div>
                <select id="select-tecnicos-edit" name="tecnicos_trabajaron[]" multiple class="hidden w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm min-h-[44px]">
                  <?php foreach ($usuarios as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= in_array((int)$u['id'], $editTecnicos) ? 'selected' : '' ?>><?= htmlspecialchars((string)$u['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="text-xs text-[var(--text-muted)] mt-1">Selecciona los técnicos que participaron en esta orden de trabajo.</div>
              </div>

              <!-- Imágenes -->
              <div class="lg:col-span-2">
                <label class="block text-sm mb-2 font-medium">Imágenes del Trabajo</label>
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
                
                <!-- Imágenes existentes -->
                <?php if (!empty($editImagenes)): ?>
                <div class="mb-4">
                  <h4 class="text-sm font-medium text-[var(--text-muted)] mb-2">Imágenes actuales (<?= count($editImagenes) ?>):</h4>
                  <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-2">
                    <?php foreach ($editImagenes as $index => $img): ?>
                      <div class="group relative overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] hover:shadow-lg transition-all duration-200">
                        <a href="<?= htmlspecialchars((string)$img['ruta'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="block">
                          <img 
                            src="<?= htmlspecialchars((string)$img['ruta'], ENT_QUOTES, 'UTF-8') ?>" 
                            alt="Imagen del trabajo" 
                            class="w-full aspect-square object-cover group-hover:scale-105 transition-transform duration-200"
                            onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
                          />
                          <div class="w-full aspect-square bg-[var(--accent)] flex items-center justify-center" style="display:none;">
                            <svg class="w-6 h-6 text-[var(--text-muted)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                            </svg>
                          </div>
                        </a>
                        <button type="button" class="absolute top-1 right-1 w-6 h-6 bg-red-500 text-white rounded-full flex items-center justify-center opacity-100 md:opacity-0 md:group-hover:opacity-100 transition-opacity duration-200 hover:bg-red-600" onclick="deleteImage(<?= $index ?>, '<?= htmlspecialchars((string)$img['ruta'], ENT_QUOTES, 'UTF-8') ?>')">
                          <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                          </svg>
                        </button>
                      </div>
                    <?php endforeach; ?>
                  </div>
                </div>
                <?php endif; ?>
                
                <!-- Agregar nuevas imágenes -->
                <div>
                  <h4 class="text-sm font-medium text-[var(--text-muted)] mb-2">Agregar nuevas imágenes:</h4>
                  <input id="imagenes-input-edit" type="file" name="imagenes[]" accept="image/*" multiple class="hidden" />
                  <label for="imagenes-input-edit" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                    </svg>
                    Seleccionar imágenes
                  </label>
                  <div id="imagenes-preview-edit" class="mt-3 grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-2"></div>
                  <div id="imagenes-counter-edit" class="text-xs text-[var(--text-muted)] mt-2" style="display:none;">
                    <span id="imagenes-count-edit">0</span> / 5 imágenes seleccionadas
                  </div>
                </div>
              </div>

              <!-- Firmas -->
              <div class="lg:col-span-2 grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div>
                  <label class="block text-sm mb-2">Firma del Técnico</label>
                  <input type="text" name="nombre_tecnico" value="<?= htmlspecialchars((string)$editDetalle['nombre_tecnico'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Nombre del técnico que firma" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm mb-2" />
                  <canvas id="firma-tecnico-edit" class="signature-pad w-full h-40 border-2 border-dashed border-gray-300 rounded-lg"></canvas>
                  <input type="hidden" name="firma_tecnico" id="firma-tecnico-data-edit" value="<?= htmlspecialchars((string)$editDetalle['firma_tecnico'], ENT_QUOTES, 'UTF-8') ?>" />
                  <button type="button" id="clear-firma-tecnico-edit" class="deep-ui-button px-3 py-1 rounded-lg mt-2 text-sm">Limpiar</button>
                </div>
                <div>
                  <label class="block text-sm mb-2">Firma del Cliente</label>
                  <input type="text" name="nombre_cliente" value="<?= htmlspecialchars((string)$editDetalle['nombre_cliente'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Nombre del cliente que firma" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm mb-2" />
                  <canvas id="firma-cliente-edit" class="signature-pad w-full h-40 border-2 border-dashed border-gray-300 rounded-lg"></canvas>
                  <input type="hidden" name="firma_cliente" id="firma-cliente-data-edit" value="<?= htmlspecialchars((string)$editDetalle['firma_cliente'], ENT_QUOTES, 'UTF-8') ?>" />
                  <button type="button" id="clear-firma-cliente-edit" class="deep-ui-button px-3 py-1 rounded-lg mt-2 text-sm">Limpiar</button>
                </div>
              </div>

              <div class="lg:col-span-2 flex items-center justify-end gap-3 pt-6 border-t border-[var(--border)]">
                <a href="?tab=detalle&id=<?= (int)$editDetalle['id'] ?>" class="deep-ui-button px-4 py-2 rounded-xl flex items-center gap-2">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                  </svg>
                  Cancelar
                </a>
                <button type="submit" class="deep-ui-button px-6 py-2 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] flex items-center gap-2">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                  </svg>
                  Actualizar Orden
                </button>
              </div>
            </form>
          <?php endif; ?>
        </div>
      </section>
      <?php elseif ($tab === 'detalle'): ?>
      <?php
        $viewId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $detalle = null;
        $materialesDetalle = [];
        $imagenesDetalle = [];
        $tecnicosDetalle = [];
        $creadorNombre = '';
        $creadorAvatar = '';
        if ($viewId > 0) {
          try {
            $st = $db->prepare('SELECT ot.*, e.nombre AS empresa_nombre, e.rut AS empresa_rut FROM ordenes_trabajo ot INNER JOIN empresas e ON e.id = ot.empresa_id WHERE ot.id = :id LIMIT 1');
            $st->execute([':id'=>$viewId]);
            $detalle = $st->fetch(PDO::FETCH_ASSOC) ?: null;
          } catch (Throwable $e) { $detalle = null; }
          
          // Obtener datos del creador
          if ($detalle && isset($detalle['creado_por'])) {
            try {
              $stU = $db->prepare('SELECT nombre, avatar FROM usuarios WHERE id = :id LIMIT 1');
              $stU->execute([':id'=>(int)$detalle['creado_por']]);
              $uRow = $stU->fetch(PDO::FETCH_ASSOC) ?: [];
              $creadorNombre = (string)($uRow['nombre'] ?? '');
              $creadorAvatar = (string)($uRow['avatar'] ?? '');
            } catch (Throwable $e) { $creadorNombre = ''; $creadorAvatar = ''; }
          }
          
          if ($detalle) {
            // Obtener materiales
            try {
              $st = $db->prepare('SELECT otm.*, m.nombre AS material_nombre FROM orden_trabajo_materiales otm LEFT JOIN materiales m ON m.id = otm.material_id WHERE otm.orden_trabajo_id = :id ORDER BY otm.id ASC');
              $st->execute([':id'=>$viewId]);
              $materialesDetalle = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $materialesDetalle = []; }
            
            // Obtener imágenes
            try {
              $st = $db->prepare('SELECT ruta, nombre_original FROM orden_trabajo_imagenes WHERE orden_trabajo_id = :id ORDER BY id DESC');
              $st->execute([':id'=>$viewId]);
              $imagenesDetalle = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $imagenesDetalle = []; }
            
            // Obtener técnicos que trabajaron
            try {
              $st = $db->prepare('SELECT ott.tecnico_id, u.nombre AS tecnico_nombre, u.avatar AS tecnico_avatar FROM orden_trabajo_tecnicos ott INNER JOIN usuarios u ON u.id = ott.tecnico_id WHERE ott.orden_trabajo_id = :id ORDER BY ott.creado_en ASC');
              $st->execute([':id'=>$viewId]);
              $tecnicosDetalle = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $tecnicosDetalle = []; }
          }
        }
      ?>
      <section class="deep-ui-card p-0 overflow-hidden">
        <?php if (!$detalle): ?>
          <div class="p-6 text-center">
            <div class="text-[var(--text-muted)]">No se encontró la orden de trabajo.</div>
            <a href="?tab=ver" class="deep-ui-button px-4 py-2 rounded-xl mt-4 inline-block">Volver al Listado</a>
          </div>
        <?php else: ?>
          <!-- Header con acciones -->
          <div class="p-6 border-b border-[var(--border)]">
            <div class="flex items-center justify-between gap-3 flex-wrap">
              <div class="flex items-center gap-3">
                <a href="?tab=ver" class="deep-ui-button px-3 py-2 rounded-xl flex items-center gap-2 w-full sm:w-auto">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                  </svg>
                  Volver
                </a>
              </div>
              
              <!-- Editar y eliminar orden -->
              <div class="flex items-center gap-2">
                <!-- Desktop: botones separados -->
                <div class="hidden md:flex items-center gap-2">
                  <a href="?tab=editar&id=<?= (int)$detalle['id'] ?>" class="deep-ui-button px-4 py-2 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                    </svg>
                    Editar Orden
                  </a>
                  <button type="button" onclick="confirmDeleteOrder(<?= (int)$detalle['id'] ?>, '<?= htmlspecialchars((string)$detalle['numero_orden'], ENT_QUOTES, 'UTF-8') ?>')" class="deep-ui-button px-4 py-2 rounded-xl bg-red-50 text-red-600 ring-1 ring-red-200 hover:bg-red-100 flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                    </svg>
                    Eliminar
                  </button>
                </div>
                
                <!-- Mobile: menú desplegable -->
                <div class="md:hidden relative">
                  <button type="button" id="actions-menu-btn" class="deep-ui-button px-4 py-2 rounded-xl flex items-center gap-2 w-full">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 5v.01M12 12v.01M12 19v.01M12 6a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2z"></path>
                    </svg>
                    Acciones
                    <svg class="w-4 h-4 ml-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                    </svg>
                  </button>
                  
                  <div id="actions-menu" class="hidden absolute right-0 top-full mt-2 w-48 bg-[var(--card)] border border-[var(--border)] rounded-xl shadow-lg z-10">
                    <div class="py-1">
                      <a href="?tab=editar&id=<?= (int)$detalle['id'] ?>" class="flex items-center gap-3 px-4 py-3 text-sm hover:bg-[var(--accent)] transition-colors">
                        <svg class="w-4 h-4 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                        </svg>
                        Editar Orden
                      </a>
                      <button type="button" onclick="confirmDeleteOrder(<?= (int)$detalle['id'] ?>, '<?= htmlspecialchars((string)$detalle['numero_orden'], ENT_QUOTES, 'UTF-8') ?>')" class="w-full flex items-center gap-3 px-4 py-3 text-sm text-red-600 hover:bg-red-50 transition-colors">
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

          <!-- Información principal -->
          <div class="p-6">
            <?php
              $detalleEstadoClass = 'badge-pendiente';
              if ($detalle['estado']==='en_proceso') $detalleEstadoClass = 'badge-en-proceso';
              elseif ($detalle['estado']==='completada') $detalleEstadoClass = 'badge-completada';
            ?>
            <div class="flex items-start justify-between gap-4 mb-4">
              <div class="flex-1">
                <div class="flex items-center gap-3 mb-2.5">
                  <span class="text-sm text-[var(--text-muted)] font-medium">Orden de Trabajo</span>
                  <span class="text-2xl font-bold text-[var(--text)]">#<?= (int)$detalle['numero_orden'] ?></span>
                  <span class="badge <?= $detalleEstadoClass ?> text-xs px-2 py-1 hidden md:inline-flex inline-flex items-center gap-1">
                    <?php if ($detalle['estado'] === 'completada'): ?>
                      <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                      </svg>
                    <?php endif; ?>
                    <?= htmlspecialchars(($detalle['estado'] === 'en_proceso' ? 'En proceso' : ucfirst((string)$detalle['estado'])), ENT_QUOTES, 'UTF-8') ?>
                  </span>
                  <span class="badge badge-gray text-xs px-2 py-1 hidden md:inline-flex"><?= htmlspecialchars((string)$detalle['codigo_trabajo'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <?php if ($creadorNombre !== ''): ?>
                  <div class="flex items-center gap-2 mb-3">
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
                
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                  <!-- Card izquierda: Información básica -->
                  <div class="deep-ui-card p-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-3 gap-y-1.5">
                    <div class="text-xs text-[var(--text-muted)]">Empresa</div>
                    <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['empresa_nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                    <?php
                    // Mostrar requerimiento asociado si existe
                    if (!empty($detalle['requerimiento_id'])) {
                      try {
                        $rq = $db->prepare('SELECT id, titulo FROM requerimientos WHERE id = :id LIMIT 1');
                        $rq->execute([':id'=> (int)$detalle['requerimiento_id']]);
                        $rqrow = $rq->fetch(PDO::FETCH_ASSOC);
                      } catch (Throwable $e) { $rqrow = null; }
                      if ($rqrow) {
                        echo '<div class="text-xs text-[var(--text-muted)]">Requerimiento Asociado</div>';
                        $url = 'requerimientos.php?tab=detalle&id=' . (int)$rqrow['id'];
                        echo '<div class="text-sm font-medium text-[var(--primary)] truncate">';
                        echo '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" class="underline hover:text-blue-600" style="text-decoration-thickness:1.5px">';
                        echo '#' . (int)$rqrow['id'] . ' - ' . htmlspecialchars((string)$rqrow['titulo'], ENT_QUOTES, 'UTF-8');
                        echo '</a>';
                        echo '</div>';
                      }
                    }
                    ?>
                    <div class="text-xs text-[var(--text-muted)]">Fecha</div>
                    <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['fecha_trabajo'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div class="text-xs text-[var(--text-muted)]">Dirección</div>
                      <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['direccion_implementacion'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div class="text-xs text-[var(--text-muted)]">Estado</div>
                      <div class="text-sm font-medium text-[var(--text)] truncate">
                        <span class="badge <?= $detalleEstadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
                          <?php if ($detalle['estado'] === 'completada'): ?>
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                          <?php endif; ?>
                          <?= htmlspecialchars(($detalle['estado'] === 'en_proceso' ? 'En proceso' : ucfirst((string)$detalle['estado'])), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                      </div>
                    </div>
                  </div>

                  <!-- Card derecha: Contacto y código -->
                  <div class="deep-ui-card p-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-3 gap-y-1.5">
                    <div class="text-xs text-[var(--text-muted)]">Contacto</div>
                    <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['contacto'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="text-xs text-[var(--text-muted)]">Teléfono</div>
                    <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['telefono'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div class="text-xs text-[var(--text-muted)]">Código de trabajo</div>
                      <div class="text-sm font-medium text-[var(--text)] truncate"><?= htmlspecialchars((string)$detalle['codigo_trabajo'], ENT_QUOTES, 'UTF-8') ?></div>
                  </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Dirección integrada en tarjeta izquierda -->

            <!-- Observaciones (versión móvil, compacta y arriba) -->
            <?php if (!empty($detalle['observaciones'])): ?>
            <div class="mb-3 md:hidden">
              <div class="deep-ui-card p-3">
                <h3 class="text-base font-semibold mb-1">Observaciones</h3>
                <div class="text-sm leading-relaxed">
                  <?= nl2br(htmlspecialchars(trim((string)$detalle['observaciones']), ENT_QUOTES, 'UTF-8')) ?>
              </div>
              </div>
            </div>
            <?php endif; ?>

            

            <!-- Materiales -->
            <?php if (!empty($materialesDetalle)): ?>
            <div class="mb-4">
              <div class="flex items-center gap-2 mb-4">
                <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                </svg>
                <h3 class="text-lg font-semibold">Materiales Utilizados</h3>
              </div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <?php foreach ($materialesDetalle as $m): ?>
                  <div class="deep-ui-card p-3 relative">
                    <span class="absolute -top-2 -right-2 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-green-100 text-green-700 border border-green-200 text-[10px] shadow-sm">
                      <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                      Agregado
                    </span>
                    <div class="flex items-center justify-between">
                      <span class="font-medium"><?= htmlspecialchars((string)($m['material_nombre'] ?: $m['material_personalizado']), ENT_QUOTES, 'UTF-8') ?></span>
                      <span class="text-sm text-[var(--text-muted)]"><?= (float)$m['cantidad'] ?> <?= htmlspecialchars((string)$m['unidad'], ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
            <?php endif; ?>

            <!-- Técnicos que trabajaron (compacto) -->
            <?php if (!empty($tecnicosDetalle)): ?>
            <div class="mb-4">
              <div class="deep-ui-card p-3">
                <div class="flex items-center gap-2 mb-2">
                  <h3 class="text-base font-semibold">Técnicos</h3>
                  <span class="badge badge-gray text-[10px] px-1.5 py-0.5"><?= count($tecnicosDetalle) ?></span>
              </div>
                <div class="flex flex-wrap gap-1.5">
                <?php foreach ($tecnicosDetalle as $t): ?>
                    <div class="flex items-center gap-1.5 px-2 py-1 bg-[var(--accent)] rounded-lg">
                    <?php if (!empty($t['tecnico_avatar'])): ?>
                        <img src="<?= htmlspecialchars((string)$t['tecnico_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$t['tecnico_nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 rounded-full object-cover" />
                    <?php else: ?>
                        <div class="w-5 h-5 bg-[var(--primary-bg)] rounded-full flex items-center justify-center">
                          <span class="text-[10px] font-medium text-[var(--primary)]"><?= htmlspecialchars(mb_strtoupper(mb_substr((string)$t['tecnico_nombre'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                      </div>
                    <?php endif; ?>
                      <span class="text-xs font-medium text-[var(--text)] truncate max-w-[120px]">
                        <?= htmlspecialchars((string)$t['tecnico_nombre'], ENT_QUOTES, 'UTF-8') ?>
                      </span>
                  </div>
                <?php endforeach; ?>
                </div>
              </div>
            </div>
            <?php endif; ?>

            <!-- Imágenes -->
            <?php if (!empty($imagenesDetalle)): ?>
            <div class="mb-6">
              <div class="flex items-center gap-2 mb-6">
                <svg class="w-5 h-5 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                </svg>
                <h3 class="text-lg font-semibold">Imágenes del Trabajo</h3>
                <span class="badge badge-gray text-xs"><?= count($imagenesDetalle) ?> imagen<?= count($imagenesDetalle) !== 1 ? 'es' : '' ?></span>
              </div>
              <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8 gap-3">
                <?php foreach ($imagenesDetalle as $img): ?>
                  <div class="group relative overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] hover:shadow-lg transition-all duration-200">
                    <a href="<?= htmlspecialchars((string)$img['ruta'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" class="block">
                      <img 
                        src="<?= htmlspecialchars((string)$img['ruta'], ENT_QUOTES, 'UTF-8') ?>" 
                        alt="Imagen del trabajo" 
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

            <!-- Firmas (simplificadas) -->
            <?php if (!empty($detalle['firma_tecnico']) || !empty($detalle['firma_cliente'])): ?>
            <div class="mb-4">
              <div class="deep-ui-card p-3">
                <h3 class="text-base font-semibold mb-2">Firmas</h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <?php if (!empty($detalle['firma_tecnico'])): ?>
                    <div>
                    <div class="text-xs text-[var(--text-muted)] mb-1">Técnico responsable<?= !empty($detalle['nombre_tecnico']) ? ':' : '' ?></div>
                      <?php if (!empty($detalle['nombre_tecnico'])): ?>
                      <div class="text-sm font-medium mb-1"><?= htmlspecialchars((string)$detalle['nombre_tecnico'], ENT_QUOTES, 'UTF-8') ?></div>
                      <?php endif; ?>
                    <div class="rounded-lg border border-[var(--border)] bg-white p-2 flex items-center justify-center">
                      <img src="<?= htmlspecialchars((string)$detalle['firma_tecnico'], ENT_QUOTES, 'UTF-8') ?>" alt="Firma técnico" class="max-h-24 w-auto object-contain" />
                  </div>
                </div>
                <?php endif; ?>
                <?php if (!empty($detalle['firma_cliente'])): ?>
                    <div>
                    <div class="text-xs text-[var(--text-muted)] mb-1">Cliente<?= !empty($detalle['nombre_cliente']) ? ':' : '' ?></div>
                      <?php if (!empty($detalle['nombre_cliente'])): ?>
                      <div class="text-sm font-medium mb-1"><?= htmlspecialchars((string)$detalle['nombre_cliente'], ENT_QUOTES, 'UTF-8') ?></div>
                      <?php endif; ?>
                    <div class="rounded-lg border border-[var(--border)] bg-white p-2 flex items-center justify-center">
                      <img src="<?= htmlspecialchars((string)$detalle['firma_cliente'], ENT_QUOTES, 'UTF-8') ?>" alt="Firma cliente" class="max-h-24 w-auto object-contain" />
                    </div>
                  </div>
                  <?php endif; ?>
                    </div>
              </div>
            </div>
            <?php endif; ?>

            <!-- Observaciones (al final, visible en desktop) -->
            <?php if (!empty($detalle['observaciones'])): ?>
            <div class="mb-4 hidden md:block">
              <div class="deep-ui-card p-3">
                <h3 class="text-base font-semibold mb-2">Observaciones</h3>
                <div class="text-sm leading-relaxed">
                  <?= nl2br(htmlspecialchars(trim((string)$detalle['observaciones']), ENT_QUOTES, 'UTF-8')) ?>
              </div>
              </div>
            </div>
            <?php endif; ?>

            
          </div>
        <?php endif; ?>
      </section>
      <?php else: ?>
      <?php
        // Filtros y listado de órdenes de trabajo (paginado)
        $qTerm = trim((string)($_GET['q'] ?? ''));
        $fEstado = trim((string)($_GET['estado'] ?? ''));
        $fCodigo = trim((string)($_GET['codigo'] ?? ''));
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 10;
        $offset = ($page - 1) * $perPage;
        $params = [];
        $where = [];
        if ($qTerm !== '') { $where[] = '(ot.numero_orden LIKE :q OR ot.direccion_implementacion LIKE :q OR e.nombre LIKE :q)'; $params[':q'] = "%$qTerm%"; }
        if ($fEstado !== '' && in_array($fEstado, ['pendiente','en_proceso','completada'], true)) { $where[] = 'ot.estado = :es'; $params[':es'] = $fEstado; }
        if ($fCodigo !== '' && in_array($fCodigo, ['TP','TN','TI'], true)) { $where[] = 'ot.codigo_trabajo = :cd'; $params[':cd'] = $fCodigo; }
        $baseFrom = ' FROM ordenes_trabajo ot INNER JOIN empresas e ON e.id = ot.empresa_id LEFT JOIN usuarios u ON u.id = ot.creado_por';
        $whereSql = !empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '';
        $total = 0;
        $totalPages = 1;
        try {
          $stC = $db->prepare('SELECT COUNT(*)' . $baseFrom . $whereSql);
          $stC->execute($params);
          $total = (int)$stC->fetchColumn();
        } catch (Throwable $e) {
          $total = 0;
        }
        $totalPages = max(1, (int)ceil($total / $perPage));
        if ($page > $totalPages) {
          $page = $totalPages;
          $offset = ($page - 1) * $perPage;
        }
        $sql = 'SELECT ot.id, ot.numero_orden, ot.fecha_trabajo, ot.estado, ot.codigo_trabajo, ot.direccion_implementacion, ot.contacto, ot.telefono, e.nombre AS empresa_nombre, u.nombre AS creador_nombre, u.avatar AS creador_avatar' . $baseFrom . $whereSql . ' ORDER BY ot.numero_orden DESC LIMIT :limit OFFSET :offset';
        $ordenes = [];
        try {
          $st = $db->prepare($sql);
          foreach ($params as $k => $v) {
            $st->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
          }
          $st->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
          $st->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
          $st->execute();
          $ordenes = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
          $ordenes = [];
        }
      ?>
      <!-- Listado de órdenes de trabajo -->
      <section class="deep-ui-card p-0 overflow-hidden">
        <div class="px-4 py-3 md:p-6 border-b border-[var(--border)] flex flex-col md:flex-row md:items-center md:justify-between gap-2">
          <h2 class="text-lg md:text-xl font-semibold">Órdenes de Trabajo Ingresadas</h2>
          <div class="md:ml-auto flex items-center gap-2">
            <button type="button" id="toggle-filtros" class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Filtrar</button>
          </div>
        </div>
        
        <div class="px-4 md:px-6 pb-4">
          <form id="filtros-form" method="get" class="deep-ui-card p-3 grid grid-cols-1 md:grid-cols-[1fr_auto_auto_auto] gap-2 mt-2 hidden">
            <input type="hidden" name="tab" value="ver" />
            <input type="text" name="q" value="<?= htmlspecialchars($qTerm, ENT_QUOTES, 'UTF-8') ?>" placeholder="Buscar por número, dirección o empresa" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full" />
            <select name="estado" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full md:w-auto">
              <option value="">Estado</option>
              <?php foreach(['pendiente'=>'Pendiente','en_proceso'=>'En Proceso','completada'=>'Completada'] as $k=>$v): ?>
                <option value="<?= $k ?>" <?= $fEstado===$k?'selected':'' ?>><?= $v ?></option>
              <?php endforeach; ?>
            </select>
            <select name="codigo" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full md:w-auto">
              <option value="">Código</option>
              <?php foreach(['TP'=>'TP','TN'=>'TN','TI'=>'TI'] as $k=>$v): ?>
                <option value="<?= $k ?>" <?= $fCodigo===$k?'selected':'' ?>><?= $v ?></option>
              <?php endforeach; ?>
            </select>
            <div class="flex gap-2">
              <button class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Aplicar</button>
              <a href="?tab=ver" class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Limpiar</a>
            </div>
          </form>
        </div>
        
        <div class="p-4 overflow-x-auto">
          <?php if (empty($ordenes)): ?>
            <div class="text-center py-8">
              <svg class="w-12 h-12 text-[var(--text-muted)] mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
              </svg>
              <p class="text-sm text-[var(--text-muted)]">No hay órdenes de trabajo registradas</p>
              <a href="?tab=ingresar" class="deep-ui-button px-4 py-2 rounded-xl mt-4 inline-block">Crear Primera Orden</a>
            </div>
          <?php else: ?>
            <table class="hidden md:table min-w-full text-sm">
              <thead class="text-left text-[var(--text-muted)]">
                <tr>
                  <th class="py-2 pr-3"># Orden</th>
                  <th class="py-2 pr-3">Empresa</th>
                  <th class="py-2 pr-3">Fecha</th>
                  <th class="py-2 pr-3">Dirección</th>
                  <th class="py-2 pr-3">Creado por</th>
                  <th class="py-2 pr-3">Estado</th>
                  <th class="py-2 pr-3 text-right">Acciones</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($ordenes as $o): ?>
                  <?php
                    $estadoClass = 'badge-pendiente';
                    if ($o['estado']==='en_proceso') $estadoClass = 'badge-en-proceso';
                    elseif ($o['estado']==='completada') $estadoClass = 'badge-completada';
                    
                    $codigoLabel = $o['codigo_trabajo'];
                  ?>
                  <tr class="border-t border-[var(--border)] hover:bg-[var(--accent)] transition-colors">
                    <td class="py-3 pr-3 font-medium">#<?= (int)$o['numero_orden'] ?></td>
                    <td class="py-3 pr-3 truncate max-w-[200px]"><?= htmlspecialchars((string)$o['empresa_nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="py-3 pr-3 text-xs text-[var(--text-muted)]"><?= htmlspecialchars((string)$o['fecha_trabajo'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-3 pr-3 truncate max-w-[200px] text-xs text-[var(--text-muted)]">📍 <?= htmlspecialchars((string)$o['direccion_implementacion'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-3 pr-3">
                      <div class="flex items-center gap-2">
                        <?php if (!empty($o['creador_avatar'])): ?>
                          <img src="<?= htmlspecialchars((string)$o['creador_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$o['creador_nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-6 h-6 rounded-full object-cover" />
                        <?php else: ?>
                          <div class="w-6 h-6 bg-[var(--accent)] rounded-full flex items-center justify-center">
                            <span class="text-xs font-medium text-[var(--text-muted)]">
                              <?= htmlspecialchars(mb_strtoupper(mb_substr((string)$o['creador_nombre'], 0, 1)), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                          </div>
                        <?php endif; ?>
                        <span class="text-sm truncate max-w-[120px]"><?= htmlspecialchars((string)$o['creador_nombre'], ENT_QUOTES, 'UTF-8') ?></span>
                      </div>
                    </td>
                    <td class="py-3 pr-3">
                      <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
                        <?php if ($o['estado'] === 'completada'): ?>
                          <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                          </svg>
                        <?php endif; ?>
                        <?= htmlspecialchars(($o['estado'] === 'en_proceso' ? 'En proceso' : ucfirst((string)$o['estado'])), ENT_QUOTES, 'UTF-8') ?>
                      </span>
                    </td>
                    <td class="py-3 pr-3 text-right whitespace-nowrap">
                      <a href="?tab=detalle&id=<?= (int)$o['id'] ?>" class="btn-action-ver px-3 py-1.5 rounded-lg text-sm inline-block">Ver</a>
                      <a href="?tab=editar&id=<?= (int)$o['id'] ?>" class="btn-action-editar px-3 py-1.5 rounded-lg text-sm inline-block ml-2">Editar</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>

            <div class="md:hidden grid grid-cols-1 gap-4">
              <?php foreach ($ordenes as $o): ?>
                <?php
                  $estadoClass = 'badge-pendiente';
                  if ($o['estado']==='en_proceso') $estadoClass = 'badge-en-proceso';
                  elseif ($o['estado']==='completada') $estadoClass = 'badge-completada';
                  
                  $codigoLabel = $o['codigo_trabajo'];
                ?>
                <div class="deep-ui-card p-3">
                  <div class="flex items-start justify-between gap-3 mb-3">
                    <div class="flex-1">
                      <div class="flex items-center gap-2 mb-2">
                        <span class="font-bold text-lg">#<?= (int)$o['numero_orden'] ?></span>
                        <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 hidden md:inline-flex inline-flex items-center gap-1">
                          <?php if ($o['estado'] === 'completada'): ?>
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                          <?php endif; ?>
                          <?= htmlspecialchars(($o['estado'] === 'en_proceso' ? 'En proceso' : ucfirst((string)$o['estado'])), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <span class="badge badge-gray text-xs px-2 py-1"><?= htmlspecialchars($codigoLabel, ENT_QUOTES, 'UTF-8') ?></span>
                      </div>
                      <div class="text-xs text-[var(--text-muted)] truncate mt-1"><?= htmlspecialchars((string)$o['empresa_nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                  </div>
                  
                  <div class="text-xs mt-1">Estado: <span class="badge <?= $estadoClass ?> text-xs px-2 py-1 inline-flex items-center gap-1">
                    <?php if ($o['estado'] === 'completada'): ?>
                      <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                      </svg>
                    <?php endif; ?>
                    <?= htmlspecialchars(($o['estado'] === 'en_proceso' ? 'En proceso' : ucfirst((string)$o['estado'])), ENT_QUOTES, 'UTF-8') ?>
                  </span></div>
                  <div class="text-[10px] text-[var(--text-muted)] mt-1">Fecha: <?= htmlspecialchars((string)$o['fecha_trabajo'], ENT_QUOTES, 'UTF-8') ?></div>
                  <div class="text-[10px] text-[var(--text-muted)] mt-1">📍 Dirección: <?= htmlspecialchars((string)$o['direccion_implementacion'], ENT_QUOTES, 'UTF-8') ?></div>
                  
                  <div class="mt-1 mb-2 flex items-center gap-2 text-sm">
                    <span class="text-[var(--text-muted)]">Creado por:</span>
                    <div class="flex items-center gap-2">
                      <?php if (!empty($o['creador_avatar'])): ?>
                        <img src="<?= htmlspecialchars((string)$o['creador_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)$o['creador_nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-5 h-5 rounded-full object-cover" />
                      <?php else: ?>
                        <div class="w-5 h-5 bg-[var(--accent)] rounded-full flex items-center justify-center">
                          <span class="text-xs font-medium text-[var(--text-muted)]">
                            <?= htmlspecialchars(mb_strtoupper(mb_substr((string)$o['creador_nombre'], 0, 1)), ENT_QUOTES, 'UTF-8') ?>
                          </span>
                        </div>
                      <?php endif; ?>
                      <span class="font-medium truncate max-w-[160px]"><?= htmlspecialchars((string)$o['creador_nombre'], ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                  </div>
                  
                  <div class="mt-2 flex gap-2">
                    <a href="?tab=detalle&id=<?= (int)$o['id'] ?>" class="btn-action-ver px-3 py-1.5 rounded-lg w-full text-center text-sm">Ver</a>
                    <a href="?tab=editar&id=<?= (int)$o['id'] ?>" class="btn-action-editar px-3 py-1.5 rounded-lg w-full text-center text-sm">Editar</a>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>

        <?php
          $qs = $_GET;
          unset($qs['page']);
          $baseUrl = 'ordenes_trabajo.php?tab=ver' . (empty($qs) ? '' : ('&' . http_build_query($qs)));
          $window = 2;
          $start = max(1, $page - $window);
          $end = min($totalPages, $page + $window);
        ?>
        <div class="px-4 md:px-6 pb-6">
          <div class="flex items-center justify-between gap-2">
            <div class="text-xs text-[var(--text-muted)]">Mostrando <?= count($ordenes) ?> de <?= (int)$total ?> órdenes de trabajo</div>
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
                <input type="tel" name="telefono" placeholder="Ej: 912345678" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm telefono-input" pattern="[0-9]*" inputmode="numeric" />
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

      <!-- Modal confirmar eliminación -->
      <div id="modal-delete-orden" class="hidden">
        <div class="confirm-overlay"></div>
        <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
          <div class="deep-ui-card w-full max-w-md p-6 relative">
            <div class="text-center">
              <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-red-100 mb-4">
                <svg class="h-6 w-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
                </svg>
              </div>
              <h3 class="text-lg font-medium text-[var(--text)] mb-2">¿Eliminar orden de trabajo?</h3>
              <p class="text-sm text-[var(--text-muted)] mb-6">
                Esta acción eliminará permanentemente la orden de trabajo <strong id="delete-orden-numero"></strong> y todos sus datos asociados (imágenes, materiales, técnicos). Esta acción no se puede deshacer.
              </p>
              <div class="flex gap-3 justify-center">
                <button type="button" id="delete-orden-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
                <button type="button" id="delete-orden-confirm" class="deep-ui-button px-4 py-2 rounded-xl bg-red-50 text-red-600 ring-1 ring-red-200 hover:bg-red-100">Eliminar</button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </main>

    <!-- Loading overlay when submitting orden de trabajo -->
    <div id="loading-overlay" class="hidden">
      <div class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
        <div class="deep-ui-card p-6 text-center min-w-[280px]">
          <div class="flex justify-center mb-4">
            <svg viewBox="25 25 50 50" class="w-12 h-12">
              <circle r="20" cy="50" cx="50"></circle>
            </svg>
          </div>
          <div id="loading-title" class="text-xl font-semibold mb-1">Registrando orden de trabajo...</div>
          <div id="loading-sub" class="text-sm text-[var(--text-muted)]">Por favor espera</div>
          <div id="loading-icon" class="mt-3 text-2xl" aria-hidden="true" style="display:none">✅</div>
        </div>
      </div>
    </div>

    <script>
      (function(){
        // Notyf helper
        function toast(type, msg){ try { const n = new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }}); if (type==='error') n.error(msg); else n.success(msg); } catch(_) {} }

        // Validación de inputs de teléfono (solo números)
        document.querySelectorAll('.telefono-input').forEach(function(input) {
          input.addEventListener('input', function(e) {
            // Remover cualquier carácter que no sea número
            this.value = this.value.replace(/[^0-9]/g, '');
          });
          
          input.addEventListener('keypress', function(e) {
            // Prevenir la entrada de caracteres que no sean números
            const char = String.fromCharCode(e.which);
            if (!/[0-9]/.test(char)) {
              e.preventDefault();
            }
          });
          
          input.addEventListener('paste', function(e) {
            // Validar al pegar
            e.preventDefault();
            const pastedText = (e.clipboardData || window.clipboardData).getData('text');
            const numbersOnly = pastedText.replace(/[^0-9]/g, '');
            this.value = numbersOnly;
          });
        });

        // Empresa select + RUT auto
        const empresaSel = document.getElementById('empresa_id');
        const empresaRut = document.getElementById('empresa_rut');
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
        
        if (mClose) mClose.addEventListener('click', closeModal);
        if (mCancel) mCancel.addEventListener('click', closeModal);
        if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });
        
        if (mForm){
          mForm.addEventListener('submit', async function(e){
            e.preventDefault();
            const formData = new FormData(mForm);
            try {
              const resp = await fetch('ordenes_trabajo.php', { method: 'POST', body: formData });
              const data = await resp.json();
              if (data && data.ok && data.empresa){
                const opt = document.createElement('option');
                opt.value = String(data.empresa.id);
                opt.textContent = data.empresa.nombre;
                opt.setAttribute('data-rut', data.empresa.rut || '');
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

        // Detectar ubicación
        const detectBtn = document.getElementById('detect-location');
        const latInput = document.getElementById('lat_tecnico');
        const lngInput = document.getElementById('lng_tecnico');
        const statusEl = document.getElementById('location-status');
        
        if (detectBtn) {
          detectBtn.addEventListener('click', function(){
            if (!navigator.geolocation) {
              toast('error', 'Geolocalización no soportada por este navegador.');
              return;
            }
            
            statusEl.textContent = 'Detectando ubicación...';
            detectBtn.disabled = true;
            
            navigator.geolocation.getCurrentPosition(
              function(position) {
                const lat = position.coords.latitude;
                const lng = position.coords.longitude;
                latInput.value = lat.toFixed(6);
                lngInput.value = lng.toFixed(6);
                statusEl.textContent = `Ubicación detectada: ${lat.toFixed(4)}, ${lng.toFixed(4)}`;
                detectBtn.disabled = false;
                toast('success', 'Ubicación detectada correctamente');
              },
              function(error) {
                statusEl.textContent = 'Error al detectar ubicación';
                detectBtn.disabled = false;
                toast('error', 'No se pudo detectar la ubicación');
              },
              { enableHighAccuracy: true, timeout: 10000, maximumAge: 60000 }
            );
          });
        }

        // Gestión de materiales
        let materialIndex = 1;
        const materialesContainer = document.getElementById('materiales-container');
        const addMaterialBtn = document.getElementById('add-material');
        
        function createMaterialRow(index) {
          return `
            <div class="material-row grid grid-cols-1 md:grid-cols-4 gap-2 items-end rounded-xl p-2 relative">
              <span class=\"material-added-badge hidden absolute -top-2 right-2 inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-green-100 text-green-700 border border-green-200 text-[10px] shadow-sm\">\n                <svg class=\"w-3 h-3\" fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z\"></path></svg>\n                Agregado\n              </span>
              <div>
                <label class="block text-xs mb-1 text-[var(--text)]">Material</label>
                <select name="materiales[${index}][material_id]" class="material-select w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                  <option value="">Seleccionar material...</option>
                  <?php foreach ($materiales as $m): ?>
                    <option value="<?= (int)$m['id'] ?>" data-unidad="<?= htmlspecialchars($m['unidad'], ENT_QUOTES, 'UTF-8') ?>" data-stock="<?= (int)($m['stock'] ?? 0) ?>"><?= htmlspecialchars($m['nombre'], ENT_QUOTES, 'UTF-8') ?></option>
                  <?php endforeach; ?>
                  <option value="__custom__">+ Otro material</option>
                </select>
                <div class="text-[10px] text-[var(--text-muted)] mt-1 stock-info" style="display:none;">Stock disponible: <span data-role="stock-val">0</span></div>
              </div>
              <div class="custom-material hidden">
                <label class="block text-xs mb-1 text-[var(--text)]">Material personalizado</label>
                <input name="materiales[${index}][material_personalizado]" placeholder="Nombre del material" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
              <div>
                <label class="block text-xs mb-1 text-[var(--text)]">Cantidad</label>
                <input type="number" name="materiales[${index}][cantidad]" min="0" placeholder="Ej: 2" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
              <div>
                <label class="block text-xs mb-1 text-[var(--text)]">Unidad</label>
                <select name="materiales[${index}][unidad]" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                  <option value="unidad">Unidad</option>
                  <option value="metros">Metros</option>
                  <option value="kg">Kilogramos</option>
                  <option value="litros">Litros</option>
                </select>
              </div>
              <div class="md:col-span-4 flex justify-end">
                <button type="button" class="remove-material deep-ui-button px-2 py-1 rounded text-sm">Eliminar</button>
              </div>
            </div>
          `;
        }
        
        if (addMaterialBtn) {
          addMaterialBtn.addEventListener('click', function(){
            const row = document.createElement('div');
            row.innerHTML = createMaterialRow(materialIndex);
            materialesContainer.appendChild(row);
            
            // Manejar cambio de material
            const select = row.querySelector('.material-select');
            const customDiv = row.querySelector('.custom-material');
            function updateRowState(){
              const rowEl = row.querySelector('.material-row');
              const badge = row.querySelector('.material-added-badge');
              const materialVal = select.value;
              const customVisible = !customDiv.classList.contains('hidden');
              const customVal = (row.querySelector('input[name*="[material_personalizado]"]')?.value || '').trim();
              const cantidadVal = parseFloat((row.querySelector('input[name*="[cantidad]"]')?.value || '').trim());
              const hasCantidad = !isNaN(cantidadVal) && cantidadVal > 0;
              const hasMaterial = (materialVal && materialVal !== '' && materialVal !== '__custom__') || (customVisible && customVal !== '');
              if (hasMaterial && hasCantidad) {
                rowEl.classList.add('row-complete');
                if (badge) badge.style.display = 'inline-flex';
              } else {
                rowEl.classList.remove('row-complete');
                if (badge) badge.style.display = 'none';
              }
            }

            function updateStockInfoForSelect(sel){
              const wrapDiv = sel.closest('div');
              const info = wrapDiv ? wrapDiv.querySelector('.stock-info') : null;
              const val = sel.value;
              if (val && val !== '' && val !== '__custom__'){
                const opt = sel.options[sel.selectedIndex];
                const stock = opt ? parseInt(opt.getAttribute('data-stock') || '0', 10) : 0;
                if (info){
                  const span = info.querySelector('[data-role="stock-val"]');
                  if (span) span.textContent = String(stock);
                  info.style.display = '';
                }
              } else {
                if (info) info.style.display = 'none';
              }
            }

            select.addEventListener('change', function(){
              if (this.value === '__custom__') {
                customDiv.classList.remove('hidden');
              } else {
                customDiv.classList.add('hidden');
                // Auto-seleccionar unidad
                const unidad = this.options[this.selectedIndex].getAttribute('data-unidad');
                if (unidad) {
                  const unidadSelect = row.querySelector('select[name*="[unidad]"]');
                  unidadSelect.value = unidad;
                }
              }
              updateStockInfoForSelect(this);
              updateRowState();
            });

            // Inicializar stock info si hay valor preseleccionado
            updateStockInfoForSelect(select);

            const cantidadInput = row.querySelector('input[name*="[cantidad]"]');
            if (cantidadInput) cantidadInput.addEventListener('input', updateRowState);
            const customInput = row.querySelector('input[name*="[material_personalizado]"]');
            if (customInput) customInput.addEventListener('input', updateRowState);
            
            // Manejar eliminación (dinámica)
            const removeBtn = row.querySelector('.remove-material');
            removeBtn.addEventListener('click', function(){
              row.remove();
            });
            
            materialIndex++;
          });
        }

        // Manejar eliminación para la fila inicial
        const initialRemove = document.querySelector('#materiales-container .material-row .remove-material');
        if (initialRemove) {
          initialRemove.addEventListener('click', function(){
            const wrap = this.closest('.material-row');
            if (wrap) wrap.remove();
          });
        }
        
        // Manejar material inicial
        const initialSelect = document.querySelector('.material-select');
        const initialCustom = document.querySelector('.custom-material');
        if (initialSelect) {
          function updateInitialRowState(){
            const rowEl = initialSelect.closest('.material-row');
            const badge = rowEl?.querySelector('.material-added-badge');
            const customInput = rowEl?.querySelector('input[name*="[material_personalizado]"]');
            const cantidadInput = rowEl?.querySelector('input[name*="[cantidad]"]');
            const materialVal = initialSelect.value;
            const customVisible = !initialCustom.classList.contains('hidden');
            const customVal = (customInput?.value || '').trim();
            const cantidadVal = parseFloat((cantidadInput?.value || '').trim());
            const hasCantidad = !isNaN(cantidadVal) && cantidadVal > 0;
            const hasMaterial = (materialVal && materialVal !== '' && materialVal !== '__custom__') || (customVisible && customVal !== '');
            if (hasMaterial && hasCantidad) {
              rowEl.classList.add('row-complete');
              if (badge) badge.style.display = 'inline-flex';
            } else {
              rowEl.classList.remove('row-complete');
              if (badge) badge.style.display = 'none';
            }
          }

          function updateInitialStockInfo(sel){
            const wrapDiv = sel.closest('div');
            const info = wrapDiv ? wrapDiv.querySelector('.stock-info') : null;
            const val = sel.value;
            if (val && val !== '' && val !== '__custom__'){
              const opt = sel.options[sel.selectedIndex];
              const stock = opt ? parseInt(opt.getAttribute('data-stock') || '0', 10) : 0;
              if (info){
                const span = info.querySelector('[data-role="stock-val"]');
                if (span) span.textContent = String(stock);
                info.style.display = '';
              }
            } else {
              if (info) info.style.display = 'none';
            }
          }

          initialSelect.addEventListener('change', function(){
            if (this.value === '__custom__') {
              initialCustom.classList.remove('hidden');
            } else {
              initialCustom.classList.add('hidden');
              const unidad = this.options[this.selectedIndex].getAttribute('data-unidad');
              if (unidad) {
                const unidadSelect = this.closest('.material-row').querySelector('select[name*="[unidad]"]');
                unidadSelect.value = unidad;
              }
            }
            updateInitialStockInfo(this);
            updateInitialRowState();
          });

          // Inicializar stock info para fila inicial
          updateInitialStockInfo(initialSelect);
          const initialCantidad = document.querySelector('.material-row input[name*="[cantidad]"]');
          if (initialCantidad) initialCantidad.addEventListener('input', updateInitialRowState);
          const initialCustomInput = document.querySelector('.material-row input[name*="[material_personalizado]"]');
          if (initialCustomInput) initialCustomInput.addEventListener('input', updateInitialRowState);
        }

        // Previews de archivos con validación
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
          const ALLOWED_TYPES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
          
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
              const reader = new FileReader();
              reader.onload = function(e){
                const wrap = document.createElement('div');
                wrap.className = 'relative rounded-lg overflow-hidden border border-[var(--border)] bg-[var(--card)] group';
                
                const a = document.createElement('a');
                a.href = e.target.result;
                a.target = '_blank';
                
                const img = document.createElement('img');
                img.src = e.target.result;
                img.alt = file.name;
                img.className = 'w-full h-24 object-cover';
                a.appendChild(img);
                
                // Badge de tamaño
                const sizeDiv = document.createElement('div');
                sizeDiv.className = 'absolute bottom-1 left-1 bg-black/70 text-white text-[9px] px-1.5 py-0.5 rounded';
                sizeDiv.textContent = formatFileSize(file.size);
                
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'absolute top-1 right-1 bg-red-500 text-white rounded-full w-6 h-6 text-xs flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity hover:bg-red-600';
                btn.innerHTML = '<svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>';
                btn.addEventListener('click', function(){
                  const arr = window._fileBuffers[inputId];
                  arr.splice(index, 1);
                  const dt = new DataTransfer();
                  arr.forEach(f=>dt.items.add(f));
                  inp.files = dt.files;
                  render();
                });
                
                wrap.appendChild(a);
                wrap.appendChild(sizeDiv);
                wrap.appendChild(btn);
                out.appendChild(wrap);
              };
              reader.readAsDataURL(file);
            });
          }
          
          inp.addEventListener('change', function(){
            const current = window._fileBuffers[inputId];
            const incoming = Array.from(inp.files || []);
            const errors = [];
            
            // Validar cada archivo
            const validFiles = incoming.filter(file => {
              // Validar tipo
              if (!ALLOWED_TYPES.includes(file.type)) {
                errors.push(`${file.name}: formato no válido (solo JPG, PNG, WEBP)`);
                return false;
              }
              
              // Validar tamaño
              if (file.size > MAX_SIZE) {
                errors.push(`${file.name}: supera el tamaño máximo de 10 MB (${formatFileSize(file.size)})`);
                return false;
              }
              
              return true;
            });
            
            // Validar cantidad total
            const totalFiles = current.length + validFiles.length;
            if (totalFiles > MAX_FILES) {
              const allowed = MAX_FILES - current.length;
              if (allowed > 0) {
                toast('error', `Solo puedes agregar ${allowed} imagen(es) más. Máximo ${MAX_FILES} imágenes.`);
                window._fileBuffers[inputId] = current.concat(validFiles.slice(0, allowed));
              } else {
                toast('error', `Ya alcanzaste el límite de ${MAX_FILES} imágenes.`);
              }
            } else {
              window._fileBuffers[inputId] = current.concat(validFiles);
            }
            
            // Mostrar errores si hay
            if (errors.length > 0) {
              errors.forEach(err => toast('error', err));
            }
            
            const dt = new DataTransfer();
            window._fileBuffers[inputId].forEach(f=>dt.items.add(f));
            inp.files = dt.files;
            render();
          });
          
          render();
        }
        setupFilePreview('imagenes-input', 'imagenes-preview');

        // Sistema de firmas mejorado para móvil y PC
        function setupSignature(canvasId, dataId, clearId) {
          const canvas = document.getElementById(canvasId);
          const dataInput = document.getElementById(dataId);
          const clearBtn = document.getElementById(clearId);
          
          if (!canvas || !dataInput || !clearBtn) return;
          
          const ctx = canvas.getContext('2d');
          let isDrawing = false;
          let lastX = 0;
          let lastY = 0;
          
          // Configurar canvas para alta resolución y mejor precisión móvil
          function resizeCanvas() {
            const rect = canvas.getBoundingClientRect();
            const dpr = window.devicePixelRatio || 1;
            
            // Usar resolución más alta para mejor precisión
            const scaleFactor = Math.max(dpr, 2);
            canvas.width = rect.width * scaleFactor;
            canvas.height = rect.height * scaleFactor;
            ctx.scale(scaleFactor, scaleFactor);
            canvas.style.width = rect.width + 'px';
            canvas.style.height = rect.height + 'px';
            
            // Configurar estilo de línea optimizado para móvil
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.lineWidth = 2.5; // Línea un poco más gruesa para móvil
            ctx.strokeStyle = '#000000';
            ctx.globalCompositeOperation = 'source-over';
            
            // Asegurar fondo blanco
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, rect.width, rect.height);
          }
          
          // Inicializar canvas
          resizeCanvas();
          window.addEventListener('resize', resizeCanvas);
          
          // Obtener coordenadas precisas mejoradas para móvil
          function getCoordinates(e) {
            const rect = canvas.getBoundingClientRect();
            
            let x, y;
            if (e.touches && e.touches.length > 0) {
              // Touch events - coordenadas más precisas
              const touch = e.touches[0];
              x = touch.clientX - rect.left;
              y = touch.clientY - rect.top;
            } else {
              // Mouse events
              x = e.clientX - rect.left;
              y = e.clientY - rect.top;
            }
            
            // Asegurar que las coordenadas estén dentro del canvas
            x = Math.max(0, Math.min(x, rect.width));
            y = Math.max(0, Math.min(y, rect.height));
            
            return { x, y };
          }
          
          // Iniciar dibujo mejorado
          function startDrawing(e) {
            e.preventDefault();
            e.stopPropagation();
            
            isDrawing = true;
            const coords = getCoordinates(e);
            lastX = coords.x;
            lastY = coords.y;
            
            // Dibujar un punto inicial para touch
            ctx.beginPath();
            ctx.arc(lastX, lastY, 1.25, 0, 2 * Math.PI);
            ctx.fill();
            
            ctx.beginPath();
            ctx.moveTo(lastX, lastY);
          }
          
          // Dibujar con mejor suavizado
          function draw(e) {
            if (!isDrawing) return;
            e.preventDefault();
            e.stopPropagation();
            
            const coords = getCoordinates(e);
            
            // Dibujar línea suave
            ctx.lineTo(coords.x, coords.y);
            ctx.stroke();
            
            lastX = coords.x;
            lastY = coords.y;
          }
          
          // Detener dibujo
          function stopDrawing(e) {
            if (!isDrawing) return;
            e.preventDefault();
            e.stopPropagation();
            
            isDrawing = false;
            dataInput.value = canvas.toDataURL('image/png');
          }
          
          // Eventos de mouse
          canvas.addEventListener('mousedown', startDrawing);
          canvas.addEventListener('mousemove', draw);
          canvas.addEventListener('mouseup', stopDrawing);
          canvas.addEventListener('mouseleave', stopDrawing);
          
          // Eventos táctiles mejorados
          canvas.addEventListener('touchstart', startDrawing, { passive: false });
          canvas.addEventListener('touchmove', draw, { passive: false });
          canvas.addEventListener('touchend', stopDrawing, { passive: false });
          canvas.addEventListener('touchcancel', stopDrawing, { passive: false });
          
          // Prevenir comportamientos no deseados en móvil
          canvas.addEventListener('touchstart', function(e) {
            e.preventDefault();
          }, { passive: false });
          
          canvas.addEventListener('touchmove', function(e) {
            e.preventDefault();
          }, { passive: false });
          
          // Limpiar firma
          clearBtn.addEventListener('click', function() {
            const rect = canvas.getBoundingClientRect();
            ctx.clearRect(0, 0, rect.width, rect.height);
            // Restaurar fondo blanco
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, rect.width, rect.height);
            dataInput.value = '';
          });
          
          // Prevenir zoom en doble tap
          let lastTouchEnd = 0;
          canvas.addEventListener('touchend', function(e) {
            const now = (new Date()).getTime();
            if (now - lastTouchEnd <= 300) {
              e.preventDefault();
            }
            lastTouchEnd = now;
          }, false);
        }
        
        // Picker de técnicos para órdenes de trabajo
        function buildTecnicosPicker(wrapperId, selectId){
          const wrapper = document.getElementById(wrapperId);
          const hiddenSelect = document.getElementById(selectId);
          if (!wrapper || !hiddenSelect) return;
          
          const container = document.createElement('div');
          container.className = 'deep-ui-card p-2';
          container.setAttribute('data-tp', 'container');
          const chips = document.createElement('div');
          chips.className = 'flex flex-wrap gap-2';
          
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
          
          hiddenSelect.addEventListener('change', renderChips);
          renderChips();
          
          const form = hiddenSelect.closest('form');
          if (form){ form.addEventListener('submit', syncHidden); }
        }

        // Inicializar picker de técnicos con selector
        function enhanceTecnicosPickerWithSelect(wrapperId, selectId){
          buildTecnicosPicker(wrapperId, selectId);
          const wrapper = document.getElementById(wrapperId);
          const hiddenSelect = document.getElementById(selectId);
          if (!wrapper || !hiddenSelect) return;
          
          const addWrap = document.createElement('div');
          addWrap.className = 'mt-2 grid grid-cols-1 sm:grid-cols-[1fr_auto] gap-2';
          const quickSelect = document.createElement('select');
          quickSelect.className = 'w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm';
          const def = document.createElement('option'); 
          def.value=''; 
          def.textContent='Seleccionar técnico...'; 
          def.disabled = true; 
          def.selected = true; 
          quickSelect.appendChild(def);
          
          Array.from(hiddenSelect.options).forEach(o=>{ 
            if (!o.value) return; 
            const opt = document.createElement('option'); 
            opt.value=o.value; 
            opt.textContent=o.textContent; 
            quickSelect.appendChild(opt); 
          });
          
          const addBtn = document.createElement('button'); 
          addBtn.type='button'; 
          addBtn.className='deep-ui-button px-3 py-2 rounded-lg'; 
          addBtn.textContent='Agregar';
          addBtn.addEventListener('click', function(){ 
            const v = quickSelect.value; 
            if (!v) return; 
            const opt = Array.from(hiddenSelect.options).find(o=>o.value===v); 
            if (opt){ 
              opt.selected = true; 
              hiddenSelect.dispatchEvent(new Event('change')); 
              quickSelect.value=''; 
            } 
          });
          
          addWrap.appendChild(quickSelect); 
          addWrap.appendChild(addBtn);
          
          const chipsContainer = wrapper.querySelector('[data-tp="container"]');
          wrapper.innerHTML = '';
          wrapper.appendChild(addWrap);
          if (chipsContainer) wrapper.appendChild(chipsContainer);
        }

        // Inicializar picker de técnicos con selector
        enhanceTecnicosPickerWithSelect('tecnicos-picker', 'select-tecnicos-ot');
        
        // Inicializar picker de técnicos para edición
        enhanceTecnicosPickerWithSelect('tecnicos-picker-edit', 'select-tecnicos-edit');

        // Gestión de materiales para edición
        let materialIndexEdit = <?= !empty($editMateriales) ? count($editMateriales) : 1 ?>;
        const materialesContainerEdit = document.getElementById('materiales-container-edit');
        const addMaterialBtnEdit = document.getElementById('add-material-edit');
        
        if (addMaterialBtnEdit && materialesContainerEdit) {
          addMaterialBtnEdit.addEventListener('click', function(){
            const row = document.createElement('div');
            row.innerHTML = createMaterialRow(materialIndexEdit);
            materialesContainerEdit.appendChild(row);
            
            // Manejar cambio de material
            const select = row.querySelector('.material-select');
            const customDiv = row.querySelector('.custom-material');
            function updateRowState(){
              const rowEl = row.querySelector('.material-row');
              const badge = row.querySelector('.material-added-badge');
              const materialVal = select.value;
              const customVisible = !customDiv.classList.contains('hidden');
              const customVal = (row.querySelector('input[name*="[material_personalizado]"]')?.value || '').trim();
              const cantidadVal = parseFloat((row.querySelector('input[name*="[cantidad]"]')?.value || '').trim());
              const hasCantidad = !isNaN(cantidadVal) && cantidadVal > 0;
              const hasMaterial = (materialVal && materialVal !== '' && materialVal !== '__custom__') || (customVisible && customVal !== '');
              if (hasMaterial && hasCantidad) {
                rowEl.classList.add('row-complete');
                if (badge) badge.style.display = 'inline-flex';
              } else {
                rowEl.classList.remove('row-complete');
                if (badge) badge.style.display = 'none';
              }
            }

            function updateStockInfoForSelect(sel){
              const wrapDiv = sel.closest('div');
              const info = wrapDiv ? wrapDiv.querySelector('.stock-info') : null;
              const val = sel.value;
              if (val && val !== '' && val !== '__custom__'){
                const opt = sel.options[sel.selectedIndex];
                const stock = opt ? parseInt(opt.getAttribute('data-stock') || '0', 10) : 0;
                if (info){
                  const span = info.querySelector('[data-role="stock-val"]');
                  if (span) span.textContent = String(stock);
                  info.style.display = '';
                }
              } else {
                if (info) info.style.display = 'none';
              }
            }

            select.addEventListener('change', function(){
              if (this.value === '__custom__') {
                customDiv.classList.remove('hidden');
              } else {
                customDiv.classList.add('hidden');
                // Auto-seleccionar unidad
                const unidad = this.options[this.selectedIndex].getAttribute('data-unidad');
                if (unidad) {
                  const unidadSelect = row.querySelector('select[name*="[unidad]"]');
                  unidadSelect.value = unidad;
                }
              }
              updateStockInfoForSelect(this);
              updateRowState();
            });

            // Inicializar stock info si hay valor preseleccionado
            updateStockInfoForSelect(select);

            const cantidadInput = row.querySelector('input[name*="[cantidad]"]');
            if (cantidadInput) cantidadInput.addEventListener('input', updateRowState);
            const customInput = row.querySelector('input[name*="[material_personalizado]"]');
            if (customInput) customInput.addEventListener('input', updateRowState);
            
            // Manejar eliminación (dinámica)
            const removeBtn = row.querySelector('.remove-material');
            removeBtn.addEventListener('click', function(){
              row.remove();
            });
            
            materialIndexEdit++;
          });
        }

        // Manejar materiales existentes en edición
        const existingMaterialRows = document.querySelectorAll('#materiales-container-edit .material-row');
        existingMaterialRows.forEach(row => {
          const select = row.querySelector('.material-select');
          const customDiv = row.querySelector('.custom-material');
          const customInput = row.querySelector('input[name*="[material_personalizado]"]');
          const cantidadInput = row.querySelector('input[name*="[cantidad]"]');
          
          function updateExistingRowState(){
            const badge = row.querySelector('.material-added-badge');
            const materialVal = select.value;
            const customVisible = !customDiv.classList.contains('hidden');
            const customVal = (customInput?.value || '').trim();
            const cantidadVal = parseFloat((cantidadInput?.value || '').trim());
            const hasCantidad = !isNaN(cantidadVal) && cantidadVal > 0;
            const hasMaterial = (materialVal && materialVal !== '' && materialVal !== '__custom__') || (customVisible && customVal !== '');
            if (hasMaterial && hasCantidad) {
              row.classList.add('row-complete');
              if (badge) badge.style.display = 'inline-flex';
            } else {
              row.classList.remove('row-complete');
              if (badge) badge.style.display = 'none';
            }
          }

          function updateExistingStockInfo(sel){
            const wrapDiv = sel.closest('div');
            const info = wrapDiv ? wrapDiv.querySelector('.stock-info') : null;
            const val = sel.value;
            if (val && val !== '' && val !== '__custom__'){
              const opt = sel.options[sel.selectedIndex];
              const stock = opt ? parseInt(opt.getAttribute('data-stock') || '0', 10) : 0;
              if (info){
                const span = info.querySelector('[data-role="stock-val"]');
                if (span) span.textContent = String(stock);
                info.style.display = '';
              }
            } else {
              if (info) info.style.display = 'none';
            }
          }

          if (select) {
            select.addEventListener('change', function(){
              if (this.value === '__custom__') {
                customDiv.classList.remove('hidden');
              } else {
                customDiv.classList.add('hidden');
                const unidad = this.options[this.selectedIndex].getAttribute('data-unidad');
                if (unidad) {
                  const unidadSelect = row.querySelector('select[name*="[unidad]"]');
                  unidadSelect.value = unidad;
                }
              }
              updateExistingStockInfo(this);
              updateExistingRowState();
            });

            // Inicializar stock info para filas existentes
            updateExistingStockInfo(select);
          }

          if (cantidadInput) cantidadInput.addEventListener('input', updateExistingRowState);
          if (customInput) customInput.addEventListener('input', updateExistingRowState);
          
          // Manejar eliminación para filas existentes
          const removeBtn = row.querySelector('.remove-material');
          if (removeBtn) {
            removeBtn.addEventListener('click', function(){
              row.remove();
            });
          }
        });

        setupSignature('firma-tecnico', 'firma-tecnico-data', 'clear-firma-tecnico');
        setupSignature('firma-cliente', 'firma-cliente-data', 'clear-firma-cliente');
        
        // Inicializar firmas para edición
        setupSignature('firma-tecnico-edit', 'firma-tecnico-data-edit', 'clear-firma-tecnico-edit');
        setupSignature('firma-cliente-edit', 'firma-cliente-data-edit', 'clear-firma-cliente-edit');
        
        // Preview de imágenes para edición
        setupFilePreview('imagenes-input-edit', 'imagenes-preview-edit');

        // Función para eliminar imágenes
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

        // Cargar firmas existentes en los canvas
        function loadExistingSignatures() {
            const firmaTecnicoData = document.getElementById('firma-tecnico-data-edit');
            const firmaClienteData = document.getElementById('firma-cliente-data-edit');
            
            if (firmaTecnicoData && firmaTecnicoData.value) {
                const canvas = document.getElementById('firma-tecnico-edit');
                if (canvas) {
                    const ctx = canvas.getContext('2d');
                    const img = new Image();
                    img.onload = function() {
                        // Limpiar canvas
                        ctx.clearRect(0, 0, canvas.width, canvas.height);
                        
                        // Calcular dimensiones para mantener proporción
                        const canvasRect = canvas.getBoundingClientRect();
                        const scaleFactor = Math.min(canvasRect.width / img.width, canvasRect.height / img.height);
                        const scaledWidth = img.width * scaleFactor;
                        const scaledHeight = img.height * scaleFactor;
                        
                        // Centrar la imagen
                        const x = (canvasRect.width - scaledWidth) / 2;
                        const y = (canvasRect.height - scaledHeight) / 2;
                        
                        // Dibujar imagen escalada y centrada
                        ctx.drawImage(img, x, y, scaledWidth, scaledHeight);
                    };
                    img.src = firmaTecnicoData.value;
                }
            }
            
            if (firmaClienteData && firmaClienteData.value) {
                const canvas = document.getElementById('firma-cliente-edit');
                if (canvas) {
                    const ctx = canvas.getContext('2d');
                    const img = new Image();
                    img.onload = function() {
                        // Limpiar canvas
                        ctx.clearRect(0, 0, canvas.width, canvas.height);
                        
                        // Calcular dimensiones para mantener proporción
                        const canvasRect = canvas.getBoundingClientRect();
                        const scaleFactor = Math.min(canvasRect.width / img.width, canvasRect.height / img.height);
                        const scaledWidth = img.width * scaleFactor;
                        const scaledHeight = img.height * scaleFactor;
                        
                        // Centrar la imagen
                        const x = (canvasRect.width - scaledWidth) / 2;
                        const y = (canvasRect.height - scaledHeight) / 2;
                        
                        // Dibujar imagen escalada y centrada
                        ctx.drawImage(img, x, y, scaledWidth, scaledHeight);
                    };
                    img.src = firmaClienteData.value;
                }
            }
        }

        // Cargar firmas cuando la página esté lista
        document.addEventListener('DOMContentLoaded', function() {
            loadExistingSignatures();
        });

        // Validación del formulario de edición
        const editForm = document.querySelector('form[method="post"][enctype="multipart/form-data"]');
        if (editForm && editForm.querySelector('input[name="__action"][value="update_orden_trabajo"]')) {
          editForm.addEventListener('submit', function(e){
            e.preventDefault();
            
            // Prevenir envío si ya se está procesando
            if (isSubmitting) {
              return;
            }
            
            // Marcar como enviando
            isSubmitting = true;
            
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Actualizando orden de trabajo...';
              if (sub) sub.textContent = 'Por favor espera';
              if (icon) icon.style.display = 'none';
            }
            
            const submitBtn = editForm.querySelector('button[type="submit"], button:not([type])');
            if (submitBtn) submitBtn.setAttribute('disabled', 'disabled');

            // Leer imágenes nuevas como base64 y adjuntar al formulario (mismo método que viajes)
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
                if (title) title.textContent = 'Actualizando orden de trabajo...';
                if (sub) sub.textContent = 'Por favor espera';
                if (list && list.length) {
                  let hidden = editForm.querySelector('input[name="imagenes_base64"]');
                  if (!hidden) { 
                    hidden = document.createElement('input'); 
                    hidden.type = 'hidden'; 
                    hidden.name = 'imagenes_base64'; 
                    editForm.appendChild(hidden); 
                  }
                  hidden.value = JSON.stringify(list);
                }
                // Deshabilitar el input file para que no se envíe
                if (fileInputEdit) fileInputEdit.disabled = true;
                // Pequeño delay para mantener overlay visible
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(editForm); }, 800);
              }).catch(function(){ 
                if (fileInputEdit) fileInputEdit.disabled = true;
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(editForm); }, 800); 
              });
            } else {
              // Si no hay imágenes nuevas, enviar directamente
              if (fileInputEdit) fileInputEdit.disabled = true;
              setTimeout(function(){ HTMLFormElement.prototype.submit.call(editForm); }, 800);
            }
          });
        }

        // Variable global para prevenir envíos duplicados
        let isSubmitting = false;
        
        // Resetear estado de envío al cargar la página
        window.addEventListener('load', function() {
          isSubmitting = false;
        });

        // Validación del formulario
        const form = document.getElementById('ot-form');
        if (form) {
          form.addEventListener('submit', function(e){
            e.preventDefault();
            
            // Prevenir envío si ya se está procesando
            if (isSubmitting) {
              return;
            }
            
            const empresa = document.getElementById('empresa_id');
            const fechaTrabajo = form.querySelector('input[name="fecha_trabajo"]');
            const direccion = form.querySelector('input[name="direccion_implementacion"]');
            const codigoTrabajo = form.querySelector('select[name="codigo_trabajo"]');
            const contacto = form.querySelector('input[name="contacto"]');
            const telefono = form.querySelector('input[name="telefono"]');
            
            const errors = [];
            if (!empresa || !empresa.value) errors.push('empresa');
            if (!fechaTrabajo || !fechaTrabajo.value) errors.push('fecha de trabajo');
            if (!direccion || !direccion.value.trim()) errors.push('dirección');
            if (!codigoTrabajo || !codigoTrabajo.value) errors.push('código de trabajo');
            
            if (errors.length) {
              toast('error', 'Completa los campos obligatorios: ' + errors.join(', ') + '.');
              return;
            }
            
            // Marcar como enviando
            isSubmitting = true;
            
            // Show loading overlay and disable submit button to avoid double submit
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            if (overlay) overlay.classList.remove('hidden');
            const submitBtn = form.querySelector('button[type="submit"], button:not([type])');
            if (submitBtn) {
              submitBtn.setAttribute('disabled', 'disabled');
            }

            // Convertir imágenes seleccionadas a base64 y adjuntar como campo oculto (igual que viajes)
            const createInputId = 'imagenes-input';
            const fileInput = document.getElementById(createInputId);
            const files = window._fileBuffers && window._fileBuffers[createInputId] ? window._fileBuffers[createInputId] : [];
            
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
                // Cambiar mensaje a "Registrando..."
                if (title) title.textContent = 'Registrando orden de trabajo...';
                if (sub) sub.textContent = 'Por favor espera';
                if (list && list.length) {
                  let hidden = form.querySelector('input[name="imagenes_base64"]');
                  if (!hidden) { 
                    hidden = document.createElement('input'); 
                    hidden.type = 'hidden'; 
                    hidden.name = 'imagenes_base64'; 
                    form.appendChild(hidden); 
                  }
                  hidden.value = JSON.stringify(list);
                }
                // Deshabilitar el input file para que no se envíe
                if (fileInput) fileInput.disabled = true;
                // Use native submit to avoid triggering this handler again
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(form); }, 800);
              }).catch(function(){ 
                if (fileInput) fileInput.disabled = true;
                setTimeout(function(){ HTMLFormElement.prototype.submit.call(form); }, 800); 
              });
            } else {
              // Si no hay imágenes, enviar directamente
              if (fileInput) fileInput.disabled = true;
              setTimeout(function(){ HTMLFormElement.prototype.submit.call(form); }, 800);
            }
          });
        }

        // Toggle filtros en listado
        const toggleBtn = document.getElementById('toggle-filtros');
        const filtrosForm = document.getElementById('filtros-form');
        if (toggleBtn && filtrosForm) {
          toggleBtn.addEventListener('click', function(){ filtrosForm.classList.toggle('hidden'); });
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
              title.textContent = 'Orden de trabajo registrada correctamente';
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
              title.textContent = 'Orden de trabajo actualizada correctamente';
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
        })();

        // Menú de acciones para móvil
        const actionsMenuBtn = document.getElementById('actions-menu-btn');
        const actionsMenu = document.getElementById('actions-menu');
        
        if (actionsMenuBtn && actionsMenu) {
          actionsMenuBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            actionsMenu.classList.toggle('hidden');
          });
          
          // Cerrar menú al hacer clic fuera
          document.addEventListener('click', function(e) {
            if (!actionsMenuBtn.contains(e.target) && !actionsMenu.contains(e.target)) {
              actionsMenu.classList.add('hidden');
            }
          });
          
          // Cerrar menú al hacer clic en una opción
          actionsMenu.addEventListener('click', function() {
            actionsMenu.classList.add('hidden');
          });
        }

        // Funcionalidad de eliminación de órdenes de trabajo
        let ordenToDelete = null;
        
        // Función para mostrar modal de confirmación
        window.confirmDeleteOrder = function(ordenId, numeroOrden) {
          ordenToDelete = ordenId;
          const modal = document.getElementById('modal-delete-orden');
          const numeroElement = document.getElementById('delete-orden-numero');
          
          if (modal && numeroElement) {
            numeroElement.textContent = '#' + numeroOrden;
            modal.classList.remove('hidden');
          }
        };
        
        // Manejar botones del modal de eliminación
        const deleteModal = document.getElementById('modal-delete-orden');
        const deleteCancel = document.getElementById('delete-orden-cancel');
        const deleteConfirm = document.getElementById('delete-orden-confirm');
        
        function closeDeleteModal() {
          if (deleteModal) {
            deleteModal.classList.add('hidden');
            ordenToDelete = null;
          }
        }
        
        if (deleteCancel) {
          deleteCancel.addEventListener('click', closeDeleteModal);
        }
        
        if (deleteModal) {
          deleteModal.addEventListener('click', function(e) {
            if (e.target === deleteModal) {
              closeDeleteModal();
            }
          });
        }
        
        if (deleteConfirm) {
          deleteConfirm.addEventListener('click', function() {
            if (ordenToDelete) {
              // Crear formulario para enviar la eliminación
              const form = document.createElement('form');
              form.method = 'POST';
              form.action = 'ordenes_trabajo/delete.php';
              form.style.display = 'none';
              
              const actionInput = document.createElement('input');
              actionInput.type = 'hidden';
              actionInput.name = '__action';
              actionInput.value = 'delete_orden_trabajo';
              form.appendChild(actionInput);
              
              const idInput = document.createElement('input');
              idInput.type = 'hidden';
              idInput.name = 'id';
              idInput.value = ordenToDelete;
              form.appendChild(idInput);
              
              document.body.appendChild(form);
              form.submit();
            }
          });
        }
      })();
    </script>
  </body>
</html>