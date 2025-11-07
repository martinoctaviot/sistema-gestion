<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

require_once __DIR__ . '/config/database.php';

// Conexión
try {
  $db = (new Database())->getConnection();
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
  die('Error de conexión.');
}

$msg = '';
$tab = isset($_GET['tab']) ? (string)$_GET['tab'] : 'ver';
$view_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$viaje_detalle = null;
$userName = (string)($_SESSION['user_nombre'] ?? 'Usuario');
$currentDate = date('d/m/Y');

// Redirigir acciones POST a archivos separados
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string)($_POST['__action'] ?? '');
  
  if ($action === 'create_viaje') {
    require_once __DIR__ . '/viajes/create.php';
        exit;
  } else if ($action === 'finish_viaje') {
    require_once __DIR__ . '/viajes/finish.php';
          exit;
  } else if ($action === 'delete_viaje') {
    require_once __DIR__ . '/viajes/delete.php';
          exit;
  } else if ($action === 'update_viaje') {
    require_once __DIR__ . '/viajes/update.php';
          exit;
  } else if ($action === 'get_viaje') {
    $viaje_id = (int)($_POST['id'] ?? 0);
    $row = null;
    if ($viaje_id > 0) {
      try {
        $stmt = $db->prepare('SELECT v.*, u.nombre AS creador_nombre, u.avatar AS creador_avatar FROM viajes v LEFT JOIN usuarios u ON u.id = v.creado_por WHERE v.id = :id LIMIT 1');
        $stmt->execute([':id' => $viaje_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
      } catch (Throwable $e) { $row = null; }
    }
    header('Content-Type: application/json');
    echo json_encode(['ok' => (bool)$row, 'viaje' => $row]);
    exit;
  }
}

// Obtener viajes activos y registrados
$viajes_activos = [];
$viajes_registrados = [];

try {
  $stmt = $db->query('SELECT v.*, u.nombre AS creador_nombre, u.avatar AS creador_avatar FROM viajes v LEFT JOIN usuarios u ON u.id = v.creado_por WHERE v.estado = "activo" ORDER BY v.creado_en DESC LIMIT 10');
  $viajes_activos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $viajes_activos = []; }

try {
  // Obtener todos los viajes completados (sin filtro de fecha)
  $stmt = $db->query('SELECT v.*, u.nombre AS creador_nombre, u.avatar AS creador_avatar FROM viajes v LEFT JOIN usuarios u ON u.id = v.creado_por WHERE v.estado = "completado" ORDER BY v.creado_en DESC LIMIT 100');
  $viajes_registrados = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $viajes_registrados = []; }

// Obtener vehículos únicos y conductores únicos para los filtros
$vehiculos_unicos = [];
$conductores_unicos = [];
$mantenciones_proximas = [];

try {
  // Vehículos únicos
  $stmt = $db->query('SELECT DISTINCT vehiculo FROM viajes WHERE vehiculo IS NOT NULL AND vehiculo != "" ORDER BY vehiculo');
  $vehiculos_unicos = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) { $vehiculos_unicos = []; }

try {
  // Conductores únicos (usuarios que han creado viajes)
  $stmt = $db->query('SELECT DISTINCT u.id, u.nombre FROM usuarios u INNER JOIN viajes v ON v.creado_por = u.id ORDER BY u.nombre');
  $conductores_unicos = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $conductores_unicos = []; }

// Calcular próximas mantenciones por vehículo (cada 10.000 km, alerta si faltan <= 1.000 km)
try {
  $stmt = $db->query('SELECT vehiculo, MAX(COALESCE(kilometraje_final, kilometraje_inicial)) AS ultimo_km FROM viajes WHERE vehiculo IS NOT NULL AND vehiculo != "" GROUP BY vehiculo');
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
  foreach ($rows as $r) {
    $veh = (string)($r['vehiculo'] ?? '');
    $ultimo = (int)($r['ultimo_km'] ?? 0);
    if ($veh === '' || $ultimo <= 0) continue;
    $proximo = (int)(ceil($ultimo / 10000) * 10000);
    $restante = $proximo - $ultimo;
    if ($restante === 0 || $restante <= 1000) {
      $mantenciones_proximas[] = [
        'vehiculo' => $veh,
        'ultimo_km' => $ultimo,
        'proximo_km' => $proximo,
        'restante_km' => $restante
      ];
    }
  }
  // Ordenar por km restante ascendente
  usort($mantenciones_proximas, function($a,$b){ return ($a['restante_km'] <=> $b['restante_km']); });
} catch (Throwable $e) { $mantenciones_proximas = []; }
// Detalle si corresponde
if ($tab === 'detalle' && $view_id > 0) {
  try {
    $st = $db->prepare('SELECT v.*, u.nombre AS creador_nombre, u.avatar AS creador_avatar FROM viajes v LEFT JOIN usuarios u ON u.id = v.creado_por WHERE v.id = :id LIMIT 1');
    $st->execute([':id' => $view_id]);
    $viaje_detalle = $st->fetch(PDO::FETCH_ASSOC) ?: null;
  } catch (Throwable $e) { $viaje_detalle = null; }
}
// Edición si corresponde
$viaje_editar = null;
if ($tab === 'editar' && $view_id > 0) {
  try {
    $st = $db->prepare('SELECT v.*, u.nombre AS creador_nombre, u.avatar AS creador_avatar FROM viajes v LEFT JOIN usuarios u ON u.id = v.creado_por WHERE v.id = :id LIMIT 1');
    $st->execute([':id' => $view_id]);
    $viaje_editar = $st->fetch(PDO::FETCH_ASSOC) ?: null;
  } catch (Throwable $e) { $viaje_editar = null; }
}
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no" />
    <title>Viajes</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" referrerpolicy="no-referrer" />
    <script type="text/javascript" src="//code.jquery.com/jquery-latest.min.js"></script>
    <script type="text/javascript" src="//hst-api.wialon.com/wsdk/script/wialon.js"></script>
    <style>
      .confirm-overlay { 
        position: fixed; 
        inset: 0; 
        background: rgba(0,0,0,0.7); 
        backdrop-filter: blur(12px); 
        z-index: 10000; 
      }
      
      /* Mejorar márgenes en móvil */
      @media (max-width: 768px) {
        .modal-content {
          margin: 1rem;
          max-height: calc(100vh - 2rem);
        }
        
        .step-content {
          padding: 0.5rem;
        }
        
        input, select, textarea {
          font-size: 16px !important; /* Previene zoom en iOS */
        }
      }
      .step-indicator { position: relative; }
      .step-indicator::after { content: ''; position: absolute; top: 50%; left: 100%; width: 100%; height: 2px; background: var(--border); transform: translateY(-50%); }
      .step-indicator:last-child::after { display: none; }
      .step-active { 
        background: var(--primary-bg); 
        color: var(--primary); 
        border: 2px solid var(--primary);
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
      }
      .step-completed { 
        background: #10b981; 
        color: white; 
        border: 2px solid #10b981;
        animation: checkmark 0.3s ease-in-out;
      }
      
      @keyframes checkmark {
        0% { transform: scale(0.8); opacity: 0.8; }
        50% { transform: scale(1.1); }
        100% { transform: scale(1); opacity: 1; }
      }
      
      /* Transiciones suaves para el contenido de pasos */
      .step-content {
        transition: opacity 0.3s ease-in-out, transform 0.3s ease-in-out;
      }
      
      .step-content.hidden {
        opacity: 0;
        transform: translateY(10px);
        pointer-events: none;
      }
      
      /* Mejoras en el modal */
      .modal-content {
        transition: transform 0.2s ease-out;
      }
      
      .modal-content:hover {
        transform: translateY(-1px);
      }
      
      /* Estilos para opciones seleccionadas en checklist */
      .checklist-option {
        transition: all 0.2s ease;
      }
      
      .checklist-option input[type="radio"]:checked + span {
        color: var(--primary);
        font-weight: 600;
      }
      
      .checklist-option:has(input[type="radio"]:checked) {
        background-color: var(--primary-bg);
        border: 1px solid var(--primary);
        transform: scale(1.02);
      }
      
      .checklist-option:has(input[type="radio"]:checked) .status-dot {
        display: inline-block;
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background-color: var(--primary);
        margin-right: 4px;
      }
      /* Estilos para el punto de estado */
      .status-dot {
        display: none;
      }
      
      /* Asegurar que las notificaciones aparezcan por encima de los modales */
      .notyf {
        z-index: 99999 !important;
      }
      
      .notyf__toast {
        z-index: 99999 !important;
      }
      
      /* Notificaciones dentro del modal */
      .modal-notification {
        position: fixed;
        top: 20px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 10002;
        background: var(--card);
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 12px 16px;
        box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        max-width: 400px;
        text-align: center;
        font-size: 14px;
        animation: slideDown 0.3s ease-out;
      }
      
      .modal-notification.success {
        background: #f0f9ff;
        border-color: #0ea5e9;
        color: #0369a1;
      }
      
      .modal-notification.error {
        background: #fef2f2;
        border-color: #ef4444;
        color: #dc2626;
      }
      
      @keyframes slideDown {
        from {
          opacity: 0;
          transform: translateX(-50%) translateY(-10px);
        }
        to {
          opacity: 1;
          transform: translateX(-50%) translateY(0);
        }
      }
      
      @keyframes slideUp {
        from {
          opacity: 1;
          transform: translateX(-50%) translateY(0);
        }
        to {
          opacity: 0;
          transform: translateX(-50%) translateY(-10px);
        }
      }
      
      /* Estilos para inputs en modo oscuro */
      input[type="number"], input[type="text"], input[type="email"], textarea, select {
        color: var(--text) !important;
        background-color: var(--accent) !important;
      }
      
      input[type="number"]::placeholder, input[type="text"]::placeholder, input[type="email"]::placeholder, textarea::placeholder {
        color: var(--text-muted) !important;
        opacity: 1;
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
      /* Badge activo con fondo rojo claro */
      .badge-activo {
        background-color: #fee2e2;
        color: #b91c1c;
        border: 1px solid #fecaca;
        font-weight: 500;
      }
      
      .dark .badge-activo {
        background-color: rgba(59, 130, 246, 0.2);
        color: #93c5fd;
        border: 1px solid rgba(59, 130, 246, 0.4);
      }
      
      .badge-completado {
        background-color: var(--primary-bg);
        color: var(--primary);
        border: 1px solid var(--primary);
        font-weight: 500;
      }
      
      /* Botón finalizar viaje - Estilo sobrio */
      .btn-finish {
        background-color: var(--primary-bg);
        color: var(--primary);
        border: 1px solid var(--primary);
        font-weight: 500;
        transition: all 0.2s ease;
      }
      
      .btn-finish:hover {
        background-color: var(--primary);
        color: white;
      }
      
      /* Efecto de actividad para cards de viajes activos - Diseño limpio */
      .card-viaje-activo {
        position: relative;
        overflow: hidden;
        border-left: 4px solid #ef4444;
      }
      
      .dark .card-viaje-activo {
        border-left-color: #3b82f6;
      }
      
      /* Efecto shimmer sutil que se mueve horizontalmente */
      .card-viaje-activo::before {
        content: '';
        position: absolute;
        top: 0;
        left: -100%;
        width: 100%;
        height: 100%;
        background: linear-gradient(90deg, 
          transparent 0%, 
          rgba(239, 68, 68, 0.08) 30%, 
          rgba(239, 68, 68, 0.12) 50%, 
          rgba(239, 68, 68, 0.08) 70%, 
          transparent 100%);
        animation: shimmerActivo 3s infinite;
        pointer-events: none;
        z-index: 0;
      }
      
      .dark .card-viaje-activo::before {
        background: linear-gradient(90deg, 
          transparent 0%, 
          rgba(59, 130, 246, 0.12) 30%, 
          rgba(59, 130, 246, 0.18) 50%, 
          rgba(59, 130, 246, 0.12) 70%, 
          transparent 100%);
      }
      
      @keyframes shimmerActivo {
        0% { left: -100%; }
        100% { left: 100%; }
      }
      
      /* Asegurar que el contenido esté por encima del shimmer */
      .card-viaje-activo > * {
        position: relative;
        z-index: 1;
      }
      /* Cards rápidas más compactas en móvil */
      .quick-card { min-height: 88px; }
      .quick-title { font-size: 13px; }
      .quick-sub { display: none; font-size: 11px; }
      @media (min-width: 640px) { .quick-title { font-size: 14px; } }
      @media (min-width: 768px) { 
        .quick-card { min-height: 116px; }
        .quick-sub { display: block; font-size: 14px; }
      }
      /* Hover sutil para cards clicables - alineado con el sistema */
      .interactive-card { transition: box-shadow 0.2s ease; }
      .interactive-card:hover { box-shadow: 0 6px 24px rgba(0, 0, 0, 0.08); }
      .dark .interactive-card:hover { box-shadow: 0 6px 24px rgba(0, 0, 0, 0.3), 0 0 0 1px rgba(255, 255, 255, 0.08); }
      
      /* Estilos para badges */
      .badge-green {
        background-color: #10b981;
        color: white;
        padding: 0.25rem 0.75rem;
        border-radius: 0.5rem;
        font-size: 0.75rem;
        font-weight: 600;
        border: 1px solid #059669;
      }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <main class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
  <?php if ($tab !== 'detalle'): ?>
  <div class="deep-ui-card p-6 mb-6 shadow-sm rounded-xl">
    <div class="flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
      
      <div class="flex flex-col">
        <h1 class="text-2xl font-bold flex items-center gap-2">
          <?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?> 👋
        </h1>
        <p class="text-[var(--text-muted)] mt-1">
          Bienvenido a la sección <strong>Viajes</strong>. Elige qué deseas hacer.
        </p>
      </div>

      <div class="text-right w-full md:w-auto">
        <span class="text-sm text-[var(--text-muted)] whitespace-nowrap">
          <?= $currentDate ?>
        </span>
      </div>
          </div>
        </div>
      </div>

      <?php if ($msg): ?>
        <div class="mb-4 p-3 rounded border border-[var(--border)] bg-[var(--card)]"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
        <script>(function(){ try { new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }}).success('<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>'); } catch(_) {} })();</script>
      <?php endif; ?>

      <?php if (isset($_GET['created']) && $_GET['created'] === '1'): ?>
        <script>(function(){ try { new Notyf({ duration: 2000, ripple: false, position: { x: 'right', y: 'bottom' }}).success('Viaje creado correctamente'); } catch(_) {} })();</script>
      <?php endif; ?>

      <?php if ($tab === 'editar'): ?>
      <!-- Editar viaje -->
      <section class="deep-ui-card p-6 mb-8">
        <div class="flex items-center justify-between gap-3 flex-wrap mb-4">
          <div>
            <h2 class="text-2xl font-bold">Editar viaje</h2>
            <p class="text-[var(--text-muted)]">Actualiza los datos iniciales y el checklist.</p>
          </div>
          <div class="flex items-center gap-2">
            <a href="?tab=detalle&id=<?= (int)$view_id ?>" class="deep-ui-button px-3 py-2 rounded-xl">Cancelar</a>
          </div>
        </div>

        <?php if (!$viaje_editar): ?>
          <div class="text-[var(--text-muted)]">No se encontró el viaje a editar.</div>
        <?php else: ?>
        <form id="form-editar-viaje" method="post" enctype="multipart/form-data" class="space-y-6">
          <input type="hidden" name="__action" value="update_viaje" />
          <input type="hidden" name="id" value="<?= (int)$viaje_editar['id'] ?>" />

          <!-- Datos del vehículo -->
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 md:gap-5">
            <div>
              <label class="block text-sm font-medium mb-2">Vehículo *</label>
              <select name="vehiculo" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm">
                <option value="">Seleccionar vehículo...</option>
                <?php
                  $vehiculosOpts = ['JMC TGCX51','CH SCZX61','DF6 SCYH94','JMC TVLC35','MAX PTKY27'];
                  $vehSel = (string)$viaje_editar['vehiculo'];
                  foreach ($vehiculosOpts as $vv):
                ?>
                  <option value="<?= htmlspecialchars($vv, ENT_QUOTES, 'UTF-8') ?>" <?= $vehSel===$vv?'selected':'' ?>><?= htmlspecialchars($vv, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
                <option value="">— Otro (especificar abajo) —</option>
              </select>
              <input name="vehiculo_custom" placeholder="Otro vehículo" class="mt-2 w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" value="" />
            </div>
            <div>
              <label class="block text-sm font-medium mb-2">Kilometraje inicial *</label>
              <input type="number" name="kilometraje_inicial" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" value="<?= (int)$viaje_editar['kilometraje_inicial'] ?>" required />
            </div>
            <div>
              <label class="block text-sm font-medium mb-2">Nivel de combustible *</label>
              <?php $cmb = (string)$viaje_editar['combustible']; ?>
              <select name="combustible" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" required>
                <?php foreach(['1/4','1/2','3/4','Lleno'] as $opt): ?>
                <option value="<?= $opt ?>" <?= $cmb===$opt?'selected':'' ?>><?= $opt ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="block text-sm font-medium mb-2">Kilometraje final (opcional)</label>
              <input type="number" name="kilometraje_final" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" value="<?= htmlspecialchars((string)($viaje_editar['kilometraje_final'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" />
              <div class="text-xs text-[var(--text-muted)] mt-1">Si lo estableces, el viaje quedará como completado.</div>
            </div>
          </div>

          <!-- Checklist de seguridad -->
          <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            <?php
              $vals = [
                'neumaticos'=> (string)$viaje_editar['neumaticos'],
                'luces'=> (string)$viaje_editar['luces'],
                'frenos'=> (string)$viaje_editar['frenos'],
                'pintura'=> (string)$viaje_editar['pintura'],
                'documentos'=> (string)$viaje_editar['documentos'],
              ];
              $labels = [
                'neumaticos'=>'Neumáticos',
                'luces'=>'Luces',
                'frenos'=>'Frenos',
                'pintura'=>'Pintura',
                'documentos'=>'Documentos',
              ];
              foreach ($labels as $name=>$label): $current = $vals[$name] ?? ''; ?>
              <div class="space-y-2">
                <div class="flex items-center justify-between">
                  <div>
                    <span class="font-medium"><?= $label ?> *</span>
                  </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                  <?php if ($name === 'documentos'): ?>
                    <label class="flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                      <input type="radio" name="<?= $name ?>" value="al_dia" <?= $current==='al_dia'?'checked':'' ?> required />
                      <span class="text-sm">✓ Al día</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                      <input type="radio" name="<?= $name ?>" value="por_vencer" <?= $current==='por_vencer'?'checked':'' ?> required />
                      <span class="text-sm">▲ Por vencer</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                      <input type="radio" name="<?= $name ?>" value="vencido" <?= $current==='vencido'?'checked':'' ?> required />
                      <span class="text-sm">X Vencido</span>
                    </label>
                  <?php else: ?>
                    <label class="flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                      <input type="radio" name="<?= $name ?>" value="ok" <?= $current==='ok'?'checked':'' ?> required />
                      <span class="text-sm">✓ OK</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                      <input type="radio" name="<?= $name ?>" value="atencion" <?= $current==='atencion'?'checked':'' ?> required />
                      <span class="text-sm">▲ Atención</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                      <input type="radio" name="<?= $name ?>" value="critico" <?= $current==='critico'?'checked':'' ?> required />
                      <span class="text-sm">X Crítico</span>
                    </label>
                  <?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
              <label class="block text-sm font-medium mb-2">Notas de daños</label>
              <textarea name="notas_danos" rows="3" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm"><?= htmlspecialchars((string)($viaje_editar['notas_danos'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>
            <div>
              <label class="block text-sm font-medium mb-2">Observación general</label>
              <textarea name="observacion_general" rows="3" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm"><?= htmlspecialchars((string)($viaje_editar['observacion_general'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>
          </div>

          <!-- Edición de imágenes -->
          <div class="space-y-4">
            <div>
              <label class="block text-sm font-medium mb-2">Imágenes del viaje</label>
              <div class="space-y-3">
            <!-- Imágenes existentes -->
            <?php
                  $viajeImgs = [];
                  try {
                    $stmtImgs = $db->prepare('SELECT ruta, nombre_original FROM viaje_imagenes WHERE viaje_id = ? ORDER BY creado_en ASC');
                    $stmtImgs->execute([(int)$viaje_editar['id']]);
                    $viajeImgs = $stmtImgs->fetchAll(PDO::FETCH_ASSOC) ?: [];
                  } catch (Throwable $e) { $viajeImgs = []; }
                ?>

                <?php if (!empty($viajeImgs)): ?>
                <div>
                  <div class="text-sm text-[var(--text-muted)] mb-2">Imágenes actuales:</div>
                  <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3" data-gallery="editar-existentes">
                    <?php foreach ($viajeImgs as $img): ?>
                      <div class="relative group">
                        <button type="button" class="block w-full" onclick="openImageModalFromThumb(this, '<?= htmlspecialchars($img['ruta'], ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($img['nombre_original'], ENT_QUOTES, 'UTF-8') ?>')">
                          <img src="<?= htmlspecialchars($img['ruta'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($img['nombre_original'], ENT_QUOTES, 'UTF-8') ?>" class="w-full aspect-square object-cover rounded-lg border border-[var(--border)]" />
                        </button>
                        <button type="button" class="absolute top-1 right-1 bg-red-500 text-white rounded-full w-6 h-6 text-xs flex items-center justify-center hover:bg-red-600 transition-colors" onclick="removeExistingImage(this, '<?= htmlspecialchars($img['ruta'], ENT_QUOTES, 'UTF-8') ?>')">
                          ×
                    </button>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
            <?php endif; ?>
            
            <!-- Agregar nuevas imágenes -->
                <div>
                  <div class="flex items-center justify-between mb-2">
                    <span class="text-sm text-[var(--text-muted)]">Agregar nuevas imágenes</span>
                    <div id="edit-fotos-counter" class="hidden text-xs text-[var(--text-muted)]">
                      <span id="edit-fotos-count">0</span> / 5 imágenes
                    </div>
                  </div>
                  
                  <!-- Área de estado de imágenes para edición -->
                  <div id="edit-fotos-status" class="hidden bg-[var(--accent)] rounded-lg p-3 border border-[var(--border)] mb-2">
                    <div class="flex items-center gap-2">
                      <div class="w-2 h-2 rounded-full bg-[var(--primary)]"></div>
                      <span class="text-sm text-[var(--text-muted)]" id="edit-fotos-status-text">Procesando imágenes...</span>
                    </div>
                  </div>
                  
                  <input id="edit-fotos-input" type="file" name="imagenes[]" accept="image/*" multiple class="hidden" />
                  <label for="edit-fotos-input" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 cursor-pointer hover:bg-[var(--primary-bg)] transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                    </svg>
                    Agregar imágenes
                  </label>
                  <div class="text-xs text-[var(--text-muted)] mt-1">Máximo 5 imágenes, 10MB cada una. Formatos: JPG, PNG, WEBP</div>
                  <div id="edit-fotos-preview" class="mt-2 grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2"></div>
                </div>
              </div>
            </div>
          </div>

          <div class="flex justify-end">
            <button type="submit" class="deep-ui-button px-6 py-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)]">Guardar cambios</button>
          </div>
        </form>
        <script>
          (function(){
            const editForm = document.getElementById('form-editar-viaje');

            // Manejar envío del formulario de edición con imágenes
            if (editForm) {
              editForm.addEventListener('submit', function(e) {
                e.preventDefault();

                // Mostrar overlay de carga
                const overlay = document.getElementById('loading-overlay');
                const title = document.getElementById('loading-title');
                const sub = document.getElementById('loading-sub');
                const icon = document.getElementById('loading-icon');
                if (overlay && title){
                  overlay.classList.remove('hidden');
                  title.textContent = 'Actualizando viaje...';
                  if (sub) sub.textContent = 'Por favor espera';
                  if (icon) icon.style.display = 'none';
                  const spinner = overlay.querySelector('svg'); if (spinner) spinner.style.display = '';
                }

                // Agregar campo para imágenes eliminadas
                if (window._deletedImages && window._deletedImages.length > 0) {
                  let deletedHidden = editForm.querySelector('input[name="imagenes_eliminadas"]');
                  if (!deletedHidden) {
                    deletedHidden = document.createElement('input');
                    deletedHidden.type = 'hidden';
                    deletedHidden.name = 'imagenes_eliminadas';
                    editForm.appendChild(deletedHidden);
                  }
                  deletedHidden.value = JSON.stringify(window._deletedImages);
                }

                // Transferir imágenes del buffer al input file real (gestionado por setupFilePreview)
                const editInputId = 'edit-fotos-input';
                const editFileInput = document.getElementById(editInputId);
                const editFiles = window._fileBuffers && window._fileBuffers[editInputId] ? window._fileBuffers[editInputId] : [];

                if (editFiles.length > 0) {
                  const dataTransfer = new DataTransfer();
                  editFiles.forEach(file => dataTransfer.items.add(file));
                  editFileInput.files = dataTransfer.files;
                }

                // Enviar formulario usando FILES tradicional
                editForm.submit();
              });
            }
          })();

          // Función para remover imágenes existentes
          function removeExistingImage(button, imagePath) {
            const imageContainer = button.closest('.relative');
            if (imageContainer) {
              // Agregar a la lista de imágenes eliminadas
              if (!window._deletedImages) window._deletedImages = [];
              window._deletedImages.push(imagePath);
              imageContainer.remove();
            }
          }
        </script>
        <?php endif; ?>
      </section>
      <?php else: ?>
      <!-- Opciones principales -->
      <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-5 gap-3 sm:gap-4 mb-6">
        <div class="deep-ui-card quick-card interactive-card p-4 sm:p-5 cursor-pointer hover:shadow-lg transition-all duration-200 h-full" onclick="openRegistrarViaje()" role="button" tabindex="0" onkeydown="if(event.key==='Enter'||event.key===' '){openRegistrarViaje();}">
          <div class="flex flex-col items-center text-center gap-2 h-full">
            <div class="p-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)]">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
              </svg>
            </div>
            <div class="flex-1 flex flex-col justify-center">
              <h3 class="quick-title font-semibold">Registrar viaje</h3>
              <p class="quick-sub text-[var(--text-muted)]">Inicia un viaje nuevo</p>
            </div>
          </div>
        </div>

        <div class="deep-ui-card quick-card interactive-card p-4 sm:p-5 cursor-pointer hover:shadow-lg transition-all duration-200 h-full" onclick="showViajesActivos()" role="button" tabindex="0" onkeydown="if(event.key==='Enter'||event.key===' '){showViajesActivos();}">
          <div class="flex flex-col items-center text-center gap-2 h-full relative">
            <div class="relative p-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)]">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
              </svg>
            </div>
            <div class="flex-1 flex flex-col justify-center">
              <h3 class="quick-title font-semibold">Viajes en curso</h3>
              <span class="quick-sub text-[var(--text-muted)]">Activos en tiempo real</span>
            </div>
          </div>
        </div>

        <div class="deep-ui-card quick-card interactive-card p-4 sm:p-5 cursor-pointer hover:shadow-lg transition-all duration-200 h-full" onclick="showViajesRegistrados()" role="button" tabindex="0" onkeydown="if(event.key==='Enter'||event.key===' '){showViajesRegistrados();}">
          <div class="flex flex-col items-center text-center gap-2 h-full">
            <div class="p-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)]">
              <i class="fa-solid fa-car text-xl sm:text-2xl"></i>
            </div>
            <div class="flex-1 flex flex-col justify-center">
              <h3 class="quick-title font-semibold">Viajes registrados</h3>
              <p class="quick-sub text-[var(--text-muted)]">Historial completo</p>
            </div>
          </div>
        </div>
        
        <div class="deep-ui-card quick-card interactive-card mant-card p-4 sm:p-5 cursor-pointer hover:shadow-lg transition-all duration-200 h-full" onclick="showMantenciones()" role="button" tabindex="0" onkeydown="if(event.key==='Enter'||event.key===' '){showMantenciones();}">
          <div class="flex flex-col items-center text-center gap-2 h-full">
            <div class="p-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)]">
              <i class="fa-solid fa-wrench text-xl sm:text-2xl"></i>
            </div>
            <div class="flex-1 flex flex-col justify-center">
              <h3 class="quick-title font-semibold">Próximas mantenciones</h3>
              <p class="quick-sub text-[var(--text-muted)]">Cercanos a 10.000 km</p>
            </div>
          </div>
        </div>

        <div class="deep-ui-card quick-card interactive-card p-4 sm:p-5 cursor-pointer hover:shadow-lg transition-all duration-200 h-full" onclick="showLogsInfracciones()" role="button" tabindex="0" onkeydown="if(event.key==='Enter'||event.key===' '){showLogsInfracciones();}">
          <div class="flex flex-col items-center text-center gap-2 h-full">
            <div class="p-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)]">
              <i class="fa-solid fa-clipboard-list text-xl sm:text-2xl"></i>
            </div>
            <div class="flex-1 flex flex-col justify-center">
              <h3 class="quick-title font-semibold">Logs</h3>
              <p class="quick-sub text-[var(--text-muted)]">Infracciones de velocidad</p>
            </div>
          </div>
        </div>
      </div>

      <!-- Contenido dinámico -->
      <div id="dynamic-content"></div>
      <?php endif; ?>
      <?php else: ?>
      <div class="deep-ui-card p-6 mb-6">
        <div class="flex items-start md:items-center justify-between gap-3 flex-wrap">
          <div class="flex-1 min-w-0">
            <div class="flex items-center gap-3">
              <h1 class="text-2xl font-bold mb-1">Detalle de Viaje</h1>
            </div>
            <div class="flex items-center gap-3">
              <p class="text-[var(--text-muted)] flex-1">Visualiza la información del viaje.</p>
              <a href="viajes.php" class="deep-ui-button px-3 py-2 rounded-xl">Volver</a>
            </div>
          </div>
        </div>
      </div>

      <section class="deep-ui-card p-6">
        <?php if (!$viaje_detalle): ?>
          <div class="text-[var(--text-muted)]">No se encontró el viaje.</div>
        <?php else: ?>
          <!-- Vista compacta mejorada -->
          <div class="deep-ui-card p-0 overflow-hidden <?= $viaje_detalle['estado'] === 'activo' ? 'card-viaje-activo' : '' ?>">
            <!-- Header compacto -->
            <div class="p-4 border-b border-[var(--border)]">
              <div class="flex items-start justify-between gap-4 flex-wrap">
                <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2 mb-2 flex-wrap">
                    <h2 class="text-xl font-bold text-[var(--text)]"><?= htmlspecialchars((string)$viaje_detalle['vehiculo'], ENT_QUOTES, 'UTF-8') ?></h2>
                    <span class="badge <?= $viaje_detalle['estado'] === 'activo' ? 'badge-activo' : 'badge-completado' ?> text-xs px-2 py-1">
                      <?= htmlspecialchars(($viaje_detalle['estado'] === 'activo' ? 'En curso' : 'Completado'), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
                  <div class="flex items-center gap-2 text-xs text-[var(--text-muted)] flex-wrap">
                  <?php
                    $creadorAvatar = (string)($viaje_detalle['creador_avatar'] ?? '');
                      $creadorNombre = (string)($viaje_detalle['creador_nombre'] ?? '—');
                  ?>
                    <?php if ($creadorNombre !== '—'): ?>
                  <?php if ($creadorAvatar !== ''): ?>
                        <img src="<?= htmlspecialchars($creadorAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="Avatar" class="w-4 h-4 rounded-full object-cover" />
                  <?php else: ?>
                        <span class="w-4 h-4 rounded-full bg-[var(--accent)] flex items-center justify-center border border-[var(--border)]">
                          <span class="text-[9px] font-semibold text-[var(--text)]"><?= htmlspecialchars(mb_strtoupper(mb_substr($creadorNombre, 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                    </span>
                  <?php endif; ?>
                      <span class="truncate"><?= htmlspecialchars($creadorNombre, ENT_QUOTES, 'UTF-8') ?></span>
                      <span>•</span>
                    <?php endif; ?>
                    <span><?= htmlspecialchars((string)$viaje_detalle['creado_en'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
              </div>
              
              <!-- Botón de acciones -->
              <div class="relative">
                  <button type="button" id="actions-menu-btn" class="deep-ui-button px-3 py-1.5 rounded-lg bg-[var(--accent)] text-[var(--text)] ring-1 ring-[var(--border)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] flex items-center gap-1.5 text-sm">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 5v.01M12 12v.01M12 19v.01M12 6a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2z"></path>
                  </svg>
                  Acciones
                </button>
                
                <!-- Menú desplegable -->
                <div id="actions-menu" class="hidden absolute right-0 top-full mt-2 w-48 bg-[var(--card)] rounded-xl shadow-lg border border-[var(--border)] z-50">
                  <div class="py-2">
                    <a href="?tab=editar&id=<?= (int)$viaje_detalle['id'] ?>" class="flex items-center gap-3 px-4 py-3 text-sm text-[var(--text)] hover:bg-[var(--accent)] transition-colors">
                      <svg class="w-4 h-4 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path>
                      </svg>
                      Editar viaje
                    </a>
                    <button type="button" onclick="confirmDeleteViaje(<?= (int)$viaje_detalle['id'] ?>, '<?= htmlspecialchars((string)$viaje_detalle['vehiculo'], ENT_QUOTES, 'UTF-8') ?>')" class="w-full flex items-center gap-3 px-4 py-3 text-sm text-red-500 hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors">
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                      </svg>
                      Eliminar viaje
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>

            <!-- Información principal en cards -->
            <div class="p-4 border-b border-[var(--border)]">
              <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3">
                <div class="deep-ui-card p-3">
                  <div class="text-[10px] text-[var(--text-muted)] uppercase tracking-wide mb-1">Kilometraje inicial</div>
                  <div class="text-base font-semibold text-[var(--text)]"><?= number_format((int)$viaje_detalle['kilometraje_inicial']) ?> km</div>
            </div>
            <?php if (!empty($viaje_detalle['kilometraje_final'])): ?>
                <div class="deep-ui-card p-3">
                  <div class="text-[10px] text-[var(--text-muted)] uppercase tracking-wide mb-1">Kilometraje final</div>
                  <div class="text-base font-semibold text-[var(--text)]"><?= number_format((int)$viaje_detalle['kilometraje_final']) ?> km</div>
            </div>
                <div class="deep-ui-card p-3">
                  <div class="text-[10px] text-[var(--text-muted)] uppercase tracking-wide mb-1">Recorridos</div>
                  <div class="text-base font-semibold text-[var(--primary)]"><?= number_format((int)$viaje_detalle['kilometraje_final'] - (int)$viaje_detalle['kilometraje_inicial']) ?> km</div>
            </div>
            <?php endif; ?>
                <div class="deep-ui-card p-3">
                  <div class="text-[10px] text-[var(--text-muted)] uppercase tracking-wide mb-1">Combustible</div>
              <div class="text-base font-semibold text-[var(--text)]"><?= htmlspecialchars((string)$viaje_detalle['combustible'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
                <?php if (!empty($viaje_detalle['notas_danos'])): ?>
                <div class="deep-ui-card p-3 col-span-2 sm:col-span-3 md:col-span-4">
                  <div class="text-[10px] text-[var(--text-muted)] uppercase tracking-wide mb-1">Notas de daños</div>
                  <div class="text-sm text-[var(--text)]"><?= nl2br(htmlspecialchars(trim((string)$viaje_detalle['notas_danos']), ENT_QUOTES, 'UTF-8')) ?></div>
                </div>
                <?php endif; ?>
                <?php if (!empty($viaje_detalle['observacion_general'])): ?>
                <div class="deep-ui-card p-3 col-span-2 sm:col-span-3 md:col-span-4">
                  <div class="text-[10px] text-[var(--text-muted)] uppercase tracking-wide mb-1">Observación general</div>
                  <div class="text-sm text-[var(--text)]"><?= nl2br(htmlspecialchars(trim((string)$viaje_detalle['observacion_general']), ENT_QUOTES, 'UTF-8')) ?></div>
                </div>
                <?php endif; ?>
            </div>
          </div>

            <!-- Formulario finalizar (si está activo) -->
            <?php if ($viaje_detalle['estado'] === 'activo'): ?>
            <div class="p-4 border-b border-[var(--border)] bg-[var(--accent)]">
              <form id="finish-form" method="post" class="flex flex-col sm:flex-row gap-3">
                <input type="hidden" name="__action" value="finish_viaje" />
                <input type="hidden" name="id" value="<?= (int)$viaje_detalle['id'] ?>" />
                <div class="flex-1">
                  <label class="block text-xs font-medium mb-1.5 text-[var(--text)]">Kilometraje final *</label>
                  <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none">
                      <svg class="w-4 h-4 text-[var(--text-muted)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                      </svg>
              </div>
                    <input name="kilometraje_final" type="number" min="<?= (int)$viaje_detalle['kilometraje_inicial'] + 1 ?>" placeholder="Ej: <?= (int)$viaje_detalle['kilometraje_inicial'] + 100 ?>" class="w-full pl-9 pr-3 py-2 rounded-lg bg-white dark:bg-gray-800 border border-[var(--border)] text-sm" required />
              </div>
                  <p class="text-[10px] text-[var(--text-muted)] mt-1">Debe ser mayor a <?= number_format((int)$viaje_detalle['kilometraje_inicial']) ?> km</p>
              </div>
                <div class="flex items-end">
                  <button type="submit" class="w-full sm:w-auto px-4 py-2 rounded-lg btn-finish flex items-center justify-center gap-2 text-sm whitespace-nowrap">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                    </svg>
                    Finalizar viaje
                  </button>
              </div>
              </form>
              </div>
            <?php endif; ?>

            <!-- Checklist de seguridad -->
            <div class="p-4 border-b border-[var(--border)]">
              <h3 class="text-sm font-semibold mb-3 flex items-center gap-1.5">
                <svg class="w-4 h-4 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                </svg>
                Checklist de Seguridad
              </h3>
              <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-2">
              <?php
                $checklistItems = [
                  'neumaticos' => ['label' => 'Neumáticos', 'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'],
                  'luces' => ['label' => 'Luces', 'icon' => 'M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z'],
                  'frenos' => ['label' => 'Frenos', 'icon' => 'M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z'],
                  'pintura' => ['label' => 'Pintura', 'icon' => 'M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01'],
                  'documentos' => ['label' => 'Documentos', 'icon' => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z']
                ];
                
                foreach ($checklistItems as $key => $item):
                  $value = strtolower((string)$viaje_detalle[$key] ?? '');
                  $isOk = ($key === 'documentos' && $value === 'al_dia') || ($key !== 'documentos' && $value === 'ok');
                  $isAtencion = ($key === 'documentos' && $value === 'por_vencer') || ($key !== 'documentos' && $value === 'atencion');
                  $isCritico = ($key === 'documentos' && $value === 'vencido') || ($key !== 'documentos' && $value === 'critico');
                  
                  $displayText = '';
                  if ($key === 'documentos') {
                    $displayText = $isOk ? '✓ AL DÍA' : ($isAtencion ? '▲ POR VENCER' : '✗ VENCIDO');
                  } else {
                    $displayText = $isOk ? '✓ OK' : ($isAtencion ? '▲ ATENCIÓN' : '✗ CRÍTICO');
                  }
              ?>
                <div class="text-center p-2.5 rounded-lg deep-ui-card">
                  <div class="flex flex-col items-center gap-2">
                    <div class="p-2 rounded-lg bg-[var(--accent)]">
                      <svg class="w-5 h-5 text-[var(--text)]" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="<?= $item['icon'] ?>"></path>
                      </svg>
                    </div>
                    <div class="text-[10px] text-[var(--text-muted)] font-semibold uppercase tracking-wide"><?= $item['label'] ?></div>
                    <div class="text-xs font-bold text-[var(--text)]"><?= $displayText ?></div>
                  </div>
                </div>
                <?php endforeach; ?>
            </div>
          </div>

          <?php
            // Buscar imágenes guardadas para este viaje desde la base de datos
            $viajeImgs = [];
            try {
              $stmt = $db->prepare('SELECT ruta, nombre_original FROM viaje_imagenes WHERE viaje_id = ? ORDER BY creado_en ASC');
              $stmt->execute([(int)$viaje_detalle['id']]);
              $viajeImgs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) { 
              error_log("Error consultando imágenes del viaje: " . $e->getMessage());
              $viajeImgs = []; 
            }
          ?>
          <?php if (!empty($viajeImgs)): ?>
            <div class="p-4 border-b border-[var(--border)] last:border-b-0">
              <div class="flex items-center gap-2 mb-3">
                <svg class="w-4 h-4 text-[var(--primary)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                </svg>
                <h3 class="text-sm font-semibold">Imágenes del Viaje</h3>
                <span class="px-1.5 py-0.5 rounded-full text-[10px] font-medium bg-[var(--accent)] text-[var(--text-muted)]"><?= count($viajeImgs) ?></span>
              </div>
              <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-5 gap-2" data-gallery="detalle">
                <?php foreach ($viajeImgs as $img): ?>
                  <button type="button" class="group relative block rounded-lg overflow-hidden border border-[var(--border)] bg-[var(--card)] hover:border-[var(--primary)] transition-all duration-200"
                          onclick="openImageModalFromThumb(this, '<?= htmlspecialchars($img['ruta'], ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars($img['nombre_original'], ENT_QUOTES, 'UTF-8') ?>')">
                    <div class="aspect-square relative overflow-hidden">
                      <img src="<?= htmlspecialchars($img['ruta'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($img['nombre_original'], ENT_QUOTES, 'UTF-8') ?>" class="w-full h-full object-cover" />
                      <div class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 transition-opacity duration-200">
                        <div class="absolute bottom-1 left-1 right-1">
                          <p class="text-white text-[10px] font-medium truncate"><?= htmlspecialchars($img['nombre_original'], ENT_QUOTES, 'UTF-8') ?></p>
              </div>
            </div>
                      <div class="absolute top-1 right-1 p-1 bg-black/50 rounded-full opacity-0 group-hover:opacity-100 transition-opacity duration-200">
                        <svg class="w-3 h-3 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v3m0 0v3m0-3h3m-3 0H7"></path>
                        </svg>
          </div>
              </div>
                  </button>
                <?php endforeach; ?>
            </div>
          </div>
          <?php endif; ?>
              </div>

        <?php endif; ?>
      </section>
      <?php endif; ?>
    </main>

    <!-- Modal Registrar Viaje -->
    <div id="modal-registrar-viaje" class="hidden">
      <div id="overlay-registrar" class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10001] flex items-center justify-center p-3 md:p-4">
        <div class="deep-ui-card w-full max-w-2xl p-5 md:p-6 relative max-h-[85vh] overflow-y-auto">
          <button id="close-registrar-viaje" class="absolute top-4 right-4 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
          
          <!-- Indicador de pasos mejorado -->
          <div class="flex items-center justify-center mb-6">
            <div class="flex items-center space-x-4">
              <div class="flex items-center">
                <div id="step-1" class="w-8 h-8 rounded-full flex items-center justify-center text-sm font-medium step-active transition-all duration-300">
                  <span class="step-number">1</span>
                  <svg class="step-check hidden w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                  </svg>
              </div>
                <span class="ml-2 text-sm font-medium text-[var(--text)]">Vehículo</span>
              </div>
              <div class="w-8 h-0.5 bg-[var(--border)] transition-colors duration-300" id="step-connector-1"></div>
              <div class="flex items-center">
                <div id="step-2" class="w-8 h-8 rounded-full flex items-center justify-center text-sm font-medium transition-all duration-300">
                  <span class="step-number">2</span>
                  <svg class="step-check hidden w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                  </svg>
                </div>
                <span class="ml-2 text-sm font-medium text-[var(--text-muted)]">Checklist</span>
              </div>
            </div>
          </div>

          <form id="form-registrar-viaje" method="post" class="space-y-6">
            <input type="hidden" name="__action" value="create_viaje" />

            <!-- Paso 1: Vehículo -->
            <div id="step-content-1" class="step-content">
              <h3 class="text-xl font-semibold mb-4">Paso 1 de 2 - Selección de vehículo</h3>
              
              <div class="space-y-4">
                <div>
                  <label class="block text-sm font-medium mb-2">Vehículo *</label>
                  <select id="vehiculo-select" name="vehiculo" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="">Seleccionar vehículo...</option>
                    <option value="JMC TGCX51">JMC TGCX51</option>
                    <option value="CH SCZX61">CH SCZX61</option>
                    <option value="DF6 SCYH94">DF6 SCYH94</option>
                    <option value="JMC TVLC35">JMC TVLC35</option>
                    <option value="MAX PTKY27">MAX PTKY27</option>
                    <option value="__custom__">+ Otro vehículo</option>
                  </select>
                </div>

                <div id="vehiculo-custom" class="hidden">
                  <label class="block text-sm font-medium mb-2">Especificar vehículo *</label>
                  <input type="text" name="vehiculo_custom" placeholder="Ej: Toyota Hilux ABC123" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                </div>
              </div>

              <div class="flex justify-end mt-6">
                <button type="button" id="next-step-1" class="deep-ui-button px-6 py-3 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)]">Siguiente</button>
              </div>
            </div>

            <!-- Paso 2: Checklist -->
            <div id="step-content-2" class="step-content hidden">
              <h3 class="text-xl font-semibold mb-4">Paso 2 de 2 - Revisión de seguridad</h3>
              
              <div class="space-y-6">
                <!-- Datos del vehículo -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 md:gap-5">
                  <div>
                    <label class="block text-sm font-medium mb-2">Kilometraje inicial *</label>
                    <input type="number" name="kilometraje_inicial" placeholder="Ej: 100.000" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" inputmode="numeric" required />
                  </div>
                  <div>
                    <label class="block text-sm font-medium mb-2">Nivel de combustible *</label>
                    <select name="combustible" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm" required>
                      <option value="">— Seleccionar —</option>
                      <option value="1/4">1/4</option>
                      <option value="1/2">1/2</option>
                      <option value="3/4">3/4</option>
                      <option value="Lleno">Lleno</option>
                    </select>
                  </div>
                </div>

                <!-- Checklist de seguridad -->
                <div class="space-y-5">
                  <h4 class="text-lg font-medium">Revisión de seguridad (obligatorio)</h4>
                  
                  <!-- Neumáticos -->
                  <div class="space-y-2">
                    <div class="flex items-center justify-between">
                      <div>
                        <span class="font-medium">Neumáticos *</span>
                        <span class="text-sm text-[var(--text-muted)] ml-2">Presión y desgaste</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="neumaticos" value="ok" class="text-green-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>✓ OK
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="neumaticos" value="atencion" class="text-yellow-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>▲ Atención
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="neumaticos" value="critico" class="text-red-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>X Crítico
                        </span>
                      </label>
                    </div>
                  </div>

                  <!-- Luces -->
                  <div class="space-y-2">
                    <div class="flex items-center justify-between">
                      <div>
                        <span class="font-medium">Luces *</span>
                        <span class="text-sm text-[var(--text-muted)] ml-2">Delanteras y traseras</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="luces" value="ok" class="text-green-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>✓ OK
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="luces" value="atencion" class="text-yellow-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>▲ Atención
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="luces" value="critico" class="text-red-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>X Crítico
                        </span>
                      </label>
                    </div>
                  </div>

                  <!-- Frenos -->
                  <div class="space-y-2">
                    <div class="flex items-center justify-between">
                      <div>
                        <span class="font-medium">Frenos *</span>
                        <span class="text-sm text-[var(--text-muted)] ml-2">Eficacia y ruidos</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="frenos" value="ok" class="text-green-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>✓ OK
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="frenos" value="atencion" class="text-yellow-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>▲ Atención
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="frenos" value="critico" class="text-red-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>X Crítico
                        </span>
                      </label>
                    </div>
                  </div>

                  <!-- Pintura -->
                  <div class="space-y-2">
                    <div class="flex items-center justify-between">
                      <div>
                        <span class="font-medium">Pintura *</span>
                        <span class="text-sm text-[var(--text-muted)] ml-2">Rayones y golpes</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="pintura" value="ok" class="text-green-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>✓ OK
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="pintura" value="atencion" class="text-yellow-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>▲ Atención
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="pintura" value="critico" class="text-red-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>X Crítico
                        </span>
                      </label>
                    </div>
                  </div>

                  <!-- Documentos -->
                  <div class="space-y-2">
                    <div class="flex items-center justify-between">
                      <div>
                        <span class="font-medium">Documentos *</span>
                        <span class="text-sm text-[var(--text-muted)] ml-2">Permisos y seguros</span>
                      </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="documentos" value="al_dia" class="text-green-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>✓ Al día
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="documentos" value="por_vencer" class="text-yellow-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>▲ Por vencer
                        </span>
                      </label>
                      <label class="checklist-option flex items-center gap-2 cursor-pointer p-2 rounded-lg bg-[var(--accent)]">
                        <input type="radio" name="documentos" value="vencido" class="text-red-500" required />
                        <span class="text-sm">
                          <span class="status-dot"></span>X Vencido
                        </span>
                      </label>
                    </div>
                  </div>
                </div>

                <!-- Detalles opcionales -->
                <div class="space-y-4">
                  <details class="group">
                    <summary class="cursor-pointer text-sm font-medium text-[var(--text-muted)] hover:text-[var(--text)]">Mostrar detalles opcionales</summary>
                    <div class="mt-4 space-y-4">
                      <div>
                        <label class="block text-sm font-medium mb-2">Notas de daños</label>
                        <textarea name="notas_danos" rows="3" placeholder="Rayas, golpes, piezas faltantes..." class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm"></textarea>
                      </div>
                      <div>
                        <label class="block text-sm font-medium mb-2">Observación general</label>
                        <textarea name="observacion_general" rows="3" placeholder="Algo para tener en cuenta..." class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm"></textarea>
                </div>

                <!-- Fotos opcional -->
                <div class="space-y-2">
                  <div class="flex items-center justify-between">
                    <label class="block text-sm font-medium">Fotos</label>
                    <div id="viaje-fotos-counter" class="hidden text-xs text-[var(--text-muted)]">
                      <span id="viaje-fotos-count">0</span> / 5 imágenes
                    </div>
                  </div>
                  
                  <!-- Área de estado de imágenes -->
                  <div id="viaje-fotos-status" class="hidden bg-[var(--accent)] rounded-lg p-3 border border-[var(--border)]">
                    <div class="flex items-center gap-2">
                      <div class="w-2 h-2 rounded-full bg-[var(--primary)]"></div>
                      <span class="text-sm text-[var(--text-muted)]" id="viaje-fotos-status-text">Procesando imágenes...</span>
                    </div>
                  </div>
                  
                  <input id="viaje-fotos-input" type="file" name="imagenes[]" accept="image/*" multiple class="hidden" />
                  <label for="viaje-fotos-input" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 cursor-pointer hover:bg-[var(--primary-bg)] transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                    </svg>
                    Agregar imágenes
                  </label>
                  <div class="text-xs text-[var(--text-muted)]">Máximo 5 imágenes, 10MB cada una. Formatos: JPG, PNG, WEBP</div>
                  <div class="flex gap-2 mt-2">
                    <button type="button" id="clear-viaje-fotos" class="text-xs px-3 py-1 bg-red-50 text-red-600 rounded-lg hover:bg-red-100 transition-colors hidden sm:hidden md:inline-flex">
                      Limpiar selección
                    </button>
                  </div>
                  <div id="viaje-fotos-preview" class="mt-2 grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2"></div>
                </div>
                    </div>
                  </details>
                </div>
              </div>

              <div class="flex flex-col-reverse md:flex-row justify-between gap-3 mt-8 pt-6 border-t border-[var(--border)]">
                <button type="button" id="prev-step-2" class="deep-ui-button px-6 py-3 rounded-xl w-full md:w-auto hover:bg-[var(--accent)] transition-colors">← Atrás</button>
                <button type="button" id="validate-step-2" class="deep-ui-button px-6 py-3 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] hover:bg-[var(--primary)] hover:text-white w-full md:w-auto transition-all duration-200">
                  <span class="flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                    Validar y continuar
                  </span>
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Modal Revisión Final Minimalista -->
    <div id="modal-review" class="hidden">
      <div id="overlay-review" class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10002] flex items-center justify-center p-4">
        <div class="w-full max-w-md bg-[var(--card)] rounded-2xl shadow-2xl max-h-[90vh] overflow-y-auto">
          <!-- Header minimalista -->
          <div class="sticky top-0 bg-[var(--accent)] border-b border-[var(--border)] px-4 py-3 flex items-center justify-between">
            <h3 class="text-lg font-semibold text-[var(--text)]">Iniciar viaje</h3>
            <button id="close-review" class="p-2 rounded-full hover:bg-[var(--primary-bg)] transition-colors" aria-label="Cerrar">
              <svg class="w-5 h-5 text-[var(--text-muted)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
              </svg>
            </button>
          </div>
          
          <!-- Contenido -->
          <div id="review-content" class="p-4 space-y-3 bg-[var(--accent)]"></div>
          
          <!-- Botones fijos en la parte inferior -->
          <div class="sticky bottom-0 bg-[var(--accent)] border-t border-[var(--border)] p-4 flex gap-3">
            <button id="cancel-review" class="flex-1 px-4 py-3 text-[var(--text-muted)] bg-[var(--card)] rounded-lg hover:bg-[var(--primary-bg)] transition-colors text-sm font-medium border border-[var(--border)]">
              Editar
            </button>
            <button id="confirm-review" class="flex-1 px-4 py-3 bg-red-500 text-white rounded-lg hover:bg-red-600 transition-colors text-sm font-medium flex items-center justify-center gap-2">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 13h1l2-3h8l2 3h1a2 2 0 012 2v2a1 1 0 01-1 1h-1a2 2 0 11-4 0H9a2 2 0 11-4 0H4a1 1 0 01-1-1v-2a2 2 0 012-2zM6 16h0M16 16h0"></path>
              </svg>
              Iniciar viaje
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal Finalizar Viaje -->
    <div id="modal-finish" class="hidden">
      <div id="overlay-finish" class="confirm-overlay"></div>
      <div id="image-viewer-root" class="fixed inset-0 z-[10002] flex items-center justify-center p-3 md:p-4">
        <div class="deep-ui-card w-full max-w-md p-5 md:p-6 relative">
          <button id="close-finish" class="absolute top-4 right-4 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
          <h3 class="text-xl font-semibold mb-1 text-[var(--text)]">Finalizar viaje</h3>
          <p class="text-sm text-[var(--text-muted)] mb-4">Ingresa el kilometraje de llegada para completar el viaje.</p>
          <form id="finish-form-modal" class="space-y-4">
            <input type="hidden" name="__action" value="finish_viaje" />
            <input type="hidden" name="id" id="finish-id" value="" />
            <div>
              <label class="block text-sm font-medium mb-2 text-[var(--text)]">Kilometraje final</label>
              <input type="number" name="kilometraje_final" id="finish-km" class="w-full pl-3 pr-3 py-3 rounded-xl bg-[var(--accent)] border-0 text-sm text-[var(--text)]" required />
              <div id="finish-help" class="text-xs text-[var(--text-muted)] mt-1"></div>
            </div>
            <div class="flex justify-end gap-2">
              <button type="button" id="cancel-finish" class="deep-ui-button px-4 py-2 rounded-lg">Cancelar</button>
              <button type="submit" class="px-4 py-2 rounded-lg btn-finish transition-colors font-medium shadow-sm hover:shadow-md">Finalizar viaje</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <!-- Modal visor de imagen con navegación -->
    <div id="modal-image-viewer" class="hidden">
      <div id="overlay-image-viewer" class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10002] flex items-center justify-center p-3 md:p-4">
        <!-- Controles fijos sobre el viewport para diseño consistente -->
        <button id="image-prev" class="fixed left-4 top-1/2 -translate-y-1/2 z-[10003] bg-black/60 text-white rounded-full w-10 h-10 flex items-center justify-center hover:bg-black/70">
          <span class="text-xl">‹</span>
        </button>
        <button id="image-next" class="fixed right-4 top-1/2 -translate-y-1/2 z-[10003] bg-black/60 text-white rounded-full w-10 h-10 flex items-center justify-center hover:bg-black/70">
          <span class="text-xl">›</span>
        </button>

        <!-- Contenedor centrado de la imagen -->
        <div id="image-viewer-frame" class="relative">
          <button id="close-image-viewer" title="Cerrar" class="absolute -top-3 -right-3 z-[10004] w-10 h-10 flex items-center justify-center bg-black/70 text-white rounded-full shadow-lg hover:bg-black/80 focus:outline-none focus:ring-2 focus:ring-white/60" aria-label="Cerrar">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
          <div class="deep-ui-card p-0 relative overflow-hidden">
            <img id="image-viewer-src" src="" alt="" class="block max-w-[92vw] max-h-[86vh] object-contain" />
          </div>
        </div>
      </div>
    </div>

    <!-- Modal confirmar eliminación -->
    <div id="modal-delete-viaje" class="hidden">
      <div class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
        <div class="deep-ui-card w-full max-w-md p-6 relative">
          <div class="text-center">
            <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-red-100 dark:bg-red-900/20 mb-4">
              <svg class="h-6 w-6 text-red-600 dark:text-red-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
              </svg>
            </div>
            <h3 class="text-lg font-medium text-[var(--text)] mb-2">¿Eliminar viaje?</h3>
            <p class="text-sm text-[var(--text-muted)] mb-6">
              Esta acción eliminará permanentemente el viaje del vehículo <strong id="delete-viaje-vehiculo" class="text-[var(--text)]"></strong> y todos sus datos asociados. Esta acción no se puede deshacer.
            </p>
            <div class="flex gap-3 justify-center">
              <button type="button" id="delete-viaje-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
              <button type="button" id="delete-viaje-confirm" class="deep-ui-button px-4 py-2 rounded-xl bg-red-50 text-red-600 ring-1 ring-red-200 hover:bg-red-100 dark:bg-red-900/20 dark:text-red-400 dark:ring-red-800 dark:hover:bg-red-900/30">Eliminar</button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Loading overlay -->
    <div id="loading-overlay" class="hidden">
      <div class="confirm-overlay"></div>
      <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
        <div class="deep-ui-card p-6 text-center min-w-[280px]">
          <div class="flex justify-center mb-4">
            <svg viewBox="25 25 50 50" class="w-12 h-12">
              <circle r="20" cy="50" cx="50"></circle>
            </svg>
          </div>
          <div id="loading-title" class="text-xl font-semibold mb-1">Procesando...</div>
          <div id="loading-sub" class="text-sm text-[var(--text-muted)]">Por favor espera</div>
          <div id="loading-icon" class="mt-3 text-2xl" aria-hidden="true" style="display:none">✅</div>
        </div>
      </div>
    </div>

    <script>
      (function(){
        let currentStep = 1;
        const modal = document.getElementById('modal-registrar-viaje');
        const closeBtn = document.getElementById('close-registrar-viaje');
        const vehiculoSelect = document.getElementById('vehiculo-select');
        const vehiculoCustom = document.getElementById('vehiculo-custom');
        const nextStep1 = document.getElementById('next-step-1');
        const prevStep2 = document.getElementById('prev-step-2');
        const validateStep2 = document.getElementById('validate-step-2');
        // Datos desde el servidor
        const viajesActivos = <?php echo json_encode($viajes_activos, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;
        const viajesRegistrados = <?php echo json_encode($viajes_registrados, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;
        const vehiculosUnicos = <?php echo json_encode($vehiculos_unicos, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;
        const conductoresUnicos = <?php echo json_encode($conductores_unicos, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;
        const dynamic = document.getElementById('dynamic-content');
        const highlightId = (new URLSearchParams(location.search)).get('highlight_id');
        const mantenciones = <?php echo json_encode($mantenciones_proximas, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); ?>;

        // Función para mostrar errores en el modal
        function showFieldError(errorId, message) {
          // Remover error anterior si existe
          const existingError = document.getElementById(errorId);
          if (existingError) {
            existingError.remove();
          }
          
          // Crear nuevo mensaje de error
          const errorDiv = document.createElement('div');
          errorDiv.id = errorId;
          errorDiv.className = 'mt-2 p-3 bg-red-50 border border-red-200 rounded-lg text-red-700 text-sm';
          errorDiv.innerHTML = `
            <div class="flex items-center gap-2">
              <svg class="w-4 h-4 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L3.732 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
              </svg>
              ${message}
            </div>
          `;
          
          // Insertar después del campo correspondiente
          if (errorId === 'vehiculo-error') {
            const vehiculoField = document.querySelector('#vehiculo-select').closest('.space-y-4');
            vehiculoField.appendChild(errorDiv);
          } else if (errorId === 'checklist-error') {
            // Buscar la sección de checklist por el título
            const checklistTitle = Array.from(document.querySelectorAll('h4')).find(h4 => h4.textContent.includes('Revisión de seguridad'));
            if (checklistTitle) {
              const checklistSection = checklistTitle.closest('.space-y-5');
              if (checklistSection) {
                checklistSection.appendChild(errorDiv);
              }
            }
          }
          
          // Auto-remover después de 5 segundos
          setTimeout(() => {
            if (errorDiv.parentNode) {
              errorDiv.remove();
            }
          }, 5000);
        }

        // Utils UI
        function badgeEstado(estado) {
          if (estado === 'activo') return '<span class="badge badge-primary">En curso</span>';
          if (estado === 'completado') return '<span class="badge badge-green">Completado</span>';
          return '';
        }

        function fmtFecha(dt) {
          if (!dt) return '';
          try {
            const d = new Date(dt.replace(' ', 'T'));
            return d.toLocaleString();
          } catch(_) { return dt; }
        }

        function fmtHora(dt) {
          if (!dt) return '';
          try {
            const d = new Date(dt.replace(' ', 'T'));
            return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
          } catch(_) { return dt; }
        }

        function iconTraffic(light) {
          if (light === 'ok') return '<span class="text-green-600">●</span>';
          if (light === 'atencion') return '<span class="text-yellow-500">●</span>';
          if (light === 'critico') return '<span class="text-red-500">●</span>';
          return '';
        }

        function renderHeader(title, count) {
          return `
            <div class="mb-4">
              <div class="flex items-center justify-between gap-3 mb-4">
                <div class="flex-1 min-w-0">
                  <h3 class="text-lg font-semibold">${title} <span class="text-[var(--text-muted)] text-sm">(${count})</span></h3>
                </div>
              </div>
              
              <!-- Botón de filtros -->
              <div class="flex justify-end mb-3">
                <button id="toggle-filtros" class="px-4 py-2.5 rounded-xl bg-[var(--accent)] text-[var(--text)] ring-1 ring-[var(--border)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] transition-colors text-sm flex items-center gap-2">
                  <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.707A1 1 0 013 7V4z"></path>
                  </svg>
                  Filtrar
                </button>
              </div>
              
              <!-- Filtros (inicialmente ocultos) -->
              <div id="filtros-container" class="hidden space-y-3 mb-3">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                  <select id="vehiculo-filter" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="">Todos los vehículos</option>
                    ${vehiculosUnicos.map(v => `<option value="${v}">${v}</option>`).join('')}
                  </select>
                  <select id="conductor-filter" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="">Todos los conductores</option>
                    ${conductoresUnicos.map(c => `<option value="${c.id}">${c.nombre}</option>`).join('')}
                  </select>
                  <select id="estado-filter" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="">Todos los estados</option>
                  <option value="activo">En curso</option>
                  <option value="completado">Completados</option>
                </select>
                </div>
                
                <!-- Filtro de fecha (solo para registrados) -->
                <div class="space-y-2">
                  <label class="block text-sm font-medium text-[var(--text-muted)]">Filtrar por fecha (opcional)</label>
                  <div class="flex flex-col sm:flex-row gap-3">
                    <input id="fecha-filtro" type="date" class="flex-1 pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                    <button id="limpiar-fecha" class="w-full sm:w-auto px-4 py-2.5 rounded-xl bg-[var(--accent)] text-[var(--text-muted)] ring-1 ring-[var(--border)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] transition-colors text-sm flex items-center justify-center gap-2">
                      <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                      </svg>
                      Limpiar fecha
                    </button>
                  </div>
                </div>
                
                <div class="flex justify-end pt-2 border-t border-[var(--border)]">
                  <button id="limpiar-filtros" class="px-4 py-2.5 rounded-xl bg-[var(--accent)] text-[var(--text-muted)] ring-1 ring-[var(--border)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] transition-colors text-sm flex items-center gap-2">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                    </svg>
                    Limpiar filtros
                  </button>
                </div>
              </div>
            </div>
          `;
        }

        function renderCard(v) {
  const creadorNombre = v.creador_nombre ? String(v.creador_nombre) : '—';
  const creadorAvatar = v.creador_avatar ? String(v.creador_avatar).trim() : '';
  const inicial = creadorNombre.trim() ? creadorNombre.trim().charAt(0).toUpperCase() : 'U';
  const isHighlight = highlightId && String(v.id) === String(highlightId);
  const isActivo = String(v.estado) === 'activo';
  const kmInicial = Number(v.kilometraje_inicial) || 0;
  const kmFinal = Number(v.kilometraje_final) || 0;
  const kmRecorridos = kmFinal > 0 ? kmFinal - kmInicial : 0;
  const combustible = String(v.combustible || '—');

  // Si es un viaje completado (registrado), hacer la card más compacta
  const isCompacta = !isActivo;

  return `
    <div class="deep-ui-card p-4 ${isHighlight ? 'ring-2 ring-[var(--primary)]' : ''} ${isActivo ? 'card-viaje-activo' : ''}" data-card-id="${String(v.id)}">
      <!-- Header con vehículo y estado -->
      <div class="mb-3">
        <div class="flex items-center gap-2.5">
          <div class="p-2 rounded-lg bg-[var(--accent)] flex-shrink-0">
            <svg class="w-5 h-5 text-[var(--text)]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 13h1l2-3h8l2 3h1a2 2 0 012 2v2a1 1 0 01-1 1h-1a2 2 0 11-4 0H9a2 2 0 11-4 0H4a1 1 0 01-1-1v-2a2 2 0 012-2zM6 16h0M16 16h0" />
          </svg>
        </div>
        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 flex-wrap">
              <h4 class="text-base font-bold text-[var(--text)] truncate">
                <a class="hover:text-[var(--primary)] transition-colors" href="viajes.php?tab=detalle&id=${String(v.id)}">
                ${String(v.vehiculo)}
              </a>
            </h4>
              <span class="px-2 py-0.5 rounded-full text-[10px] font-medium ${isActivo ? 'badge-activo' : 'badge-completado'}">
                ${isActivo ? 'En curso' : 'Completado'}
              </span>
            </div>
          </div>
        </div>
          </div>

      <!-- Información principal -->
      <div class="mb-3 space-y-2">
        ${kmFinal > 0 ? `
          <div class="grid grid-cols-2 gap-2 text-xs">
            <div>
              <div class="text-[10px] text-[var(--text-muted)] mb-0.5">Km inicial</div>
              <div class="text-sm font-semibold text-[var(--text)]">${kmInicial.toLocaleString()} km</div>
              </div>
            <div>
              <div class="text-[10px] text-[var(--text-muted)] mb-0.5">Km final</div>
              <div class="text-sm font-semibold text-[var(--text)]">${kmFinal.toLocaleString()} km</div>
            </div>
          </div>
          <div class="pt-2 border-t border-[var(--border)]">
            <div class="flex items-baseline gap-2">
              <span class="text-xs text-[var(--text-muted)]">Recorridos:</span>
              <span class="text-lg font-bold text-[var(--primary)]">${kmRecorridos.toLocaleString()} km</span>
        </div>
          </div>
        ` : `
          <div>
            <div class="text-[10px] text-[var(--text-muted)] mb-0.5">Km inicial</div>
            <div class="text-base font-semibold text-[var(--text)]">${kmInicial.toLocaleString()} km</div>
          </div>
        `}
      </div>

      <!-- Footer con creador y acción -->
      <div class="flex items-center justify-between gap-3 pt-3 border-t border-[var(--border)]">
        <div class="flex items-center gap-2 flex-1 min-w-0">
          ${creadorAvatar ? `
            <img src="${creadorAvatar}" alt="Avatar" class="w-6 h-6 rounded-full object-cover flex-shrink-0" />
          ` : `
            <span class="w-6 h-6 rounded-full bg-[var(--accent)] flex items-center justify-center border border-[var(--border)] flex-shrink-0">
              <span class="text-xs font-semibold text-[var(--text)]">${inicial}</span>
            </span>
          `}
          <div class="min-w-0 flex-1">
            <div class="text-xs font-medium text-[var(--text)] break-words">${creadorNombre}</div>
            <div class="text-[10px] text-[var(--text-muted)]">${fmtFecha(v.creado_en)}</div>
          </div>
        </div>
        ${
          isActivo
            ? `
              <button class="px-3 py-1.5 rounded-lg btn-finish text-xs flex items-center gap-1.5 flex-shrink-0"
                title="Finalizar viaje" data-open-finish="${String(v.id)}">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                </svg>
                <span>Finalizar</span>
              </button>
          `
          : `
              <a href="viajes.php?tab=detalle&id=${String(v.id)}" class="px-3 py-1.5 rounded-lg deep-ui-button bg-[var(--accent)] text-[var(--text)] ring-1 ring-[var(--border)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] transition-colors flex items-center gap-1.5 text-xs flex-shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                </svg>
                <span>Ver</span>
              </a>
          `
      }
      </div>
    </div>
  `;
}


        function renderListado(title, items) {
          const header = renderHeader(title, items.length);
          const cards = items.map(renderCard).join('');
          return `
            <div class="deep-ui-card p-6">
              ${header}
              <div class="text-sm text-[var(--text-muted)] mb-3">Listado de viajes en curso y completados.</div>
              <div id="cards-container" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3">${cards || '<div class="text-[var(--text-muted)]">Sin resultados.</div>'}</div>
            </div>
          `;
        }

        // Estilo tipo Uber para viajes activos (lista compacta con información primaria y CTA)
        function renderActivosUber(items) {
          const count = items.length;
          function row(v){
            const veh = String(v.vehiculo || '—');
            const hora = fmtHora(v.creado_en);
            const fecha = fmtFecha(v.creado_en);
            const avatar = v.creador_avatar ? `<img src="${String(v.creador_avatar)}" class=\"w-8 h-8 rounded-full object-cover\" alt=\"\">` : `<span class=\"w-8 h-8 rounded-full bg-[var(--accent)] flex items-center justify-center\"><span class=\"text-[11px] font-semibold text-[var(--primary)]\">${(String(v.creador_nombre||'U')).charAt(0).toUpperCase()}</span></span>`;
            return `
              <div class=\"group p-3 rounded-xl hover:bg-[var(--accent)] transition-colors border border-[var(--border)] flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 card-viaje-activo\">\n                <div class=\"flex items-center gap-3 min-w-0\">\n                  ${avatar}\n                  <div class=\"min-w-0\">\n                    <div class=\"flex items-center gap-2\">\n                      <span class=\"font-semibold text-[var(--text)] truncate flex items-center gap-1.5\"><i class=\"fa-solid fa-car text-[var(--text-muted)]\"></i>${veh}</span>\n                       <span class=\"px-2 py-0.5 rounded-md text-xs badge-activo\">Activo</span>\n                    </div>\n                    <div class=\"text-xs text-[var(--text-muted)] truncate\">${String(v.creador_nombre||'—')} • ${fecha}</div>\n                  </div>\n                </div>\n                <div class=\"items-center gap-2 hidden sm:flex\">\n                  <button class=\"px-3 py-1.5 rounded-lg text-xs transition-colors btn-finish\" title=\"Finalizar viaje\" data-open-finish=\"${String(v.id)}\">Finalizar</button>\n                  <a href=\"viajes.php?tab=detalle&id=${String(v.id)}\" class=\"px-2 py-1 rounded-lg hover:bg-[var(--primary-bg)] text-[var(--text-muted)] hover:text-[var(--primary)] transition-colors\" title=\"Ver\">\n                    <svg class=\"w-5 h-5\" fill=\"none\" stroke=\"currentColor\" viewBox=\"0 0 24 24\"> <path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M15 12a3 3 0 11-6 0 3 3 0 016 0z\"/> <path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z\"/></svg>\n                  </a>\n                </div>\n                <div class=\"sm:hidden\">\n                  <div class=\"flex gap-2\">\n                    <button class=\"flex-1 px-3 py-2 rounded-lg text-sm font-medium transition-colors btn-finish\" data-open-finish=\"${String(v.id)}\">Finalizar viaje</button>\n                    <a class=\"px-3 py-2 rounded-lg bg-[var(--accent)] text-[var(--text)] text-sm ring-1 ring-[var(--border)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] transition-colors\" href=\"viajes.php?tab=detalle&id=${String(v.id)}\">Ver</a>\n                  </div>\n                </div>\n              </div>`;
          }
          const rows = items.map(row).join('');
          return `
            <div class=\"deep-ui-card p-6\">\n              <div class=\"mb-3\">\n                <div class=\"flex items-center justify-between\">\n                  <h3 class=\"text-lg font-semibold\">Viajes activos <span class=\"text-[var(--text-muted)] text-sm\">(${count})</span></h3>\n                </div>\n              </div>\n              <div class=\"space-y-2\">${rows || '<div class="text-[var(--text-muted)]">Sin viajes activos.</div>'}</div>\n              <div class=\"mt-2 text-xs text-[var(--text-muted)]\">Actualizado: ${new Date().toLocaleTimeString()}</div>\n            </div>\n          `;
        }

        function renderMantenciones(items) {
          const count = items.length;
          function barColor(p){
            if (p >= 95) return 'bg-red-500';
            if (p >= 85) return 'bg-orange-400';
            return 'bg-yellow-300';
          }
          const cards = items.map(i => {
            const ultimo = Number(i.ultimo_km);
            const proximo = Number(i.proximo_km);
            const restante = Number(i.restante_km);
            const progreso = Math.min(99.9, Math.max(0, ((ultimo % 10000) / 10000) * 100));
            const color = barColor(progreso);
            const crit = restante === 0;
            return `
              <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-4 hover:shadow transition-shadow">
                <div class="flex items-center justify-between mb-2">
                  <div class="text-base font-semibold text-[var(--text)] truncate flex items-center gap-1.5"><i class="fa-solid fa-car text-[var(--text-muted)]"></i>${String(i.vehiculo)}</div>
                  <span class="px-2 py-0.5 rounded-md text-xs ${crit ? 'bg-red-100 text-red-700 ring-1 ring-red-200' : 'bg-yellow-100 text-yellow-700 ring-1 ring-yellow-200'}">${crit ? 'Mantención HOY' : 'Próxima mantención'}</span>
                </div>
                <div class="text-xs text-[var(--text-muted)] mb-2">Km actual <span class="text-[var(--text)] font-medium">${ultimo.toLocaleString()} km</span> • Próximo a <span class="text-[var(--text)] font-medium">${proximo.toLocaleString()} km</span></div>
                <div class="h-2 w-full rounded-full bg-[var(--accent)] overflow-hidden">
                  <div class="h-full ${color}" style="width:${progreso}%"></div>
                </div>
                <div class="mt-2 text-xs ${crit ? 'text-red-600' : 'text-yellow-700'}">${restante.toLocaleString()} km restantes</div>
              </div>
            `;
          }).join('');
          return `
            <div class="deep-ui-card p-6">
              <div class="mb-4">
                <div class="flex items-center justify-between gap-3 mb-2">
                  <div class="flex-1 min-w-0">
                    <h3 class="text-lg font-semibold">Próximas mantenciones <span class="text-[var(--text-muted)] text-sm">(${count})</span></h3>
                  </div>
                </div>
                <div class="inline-flex items-center gap-2 px-2.5 py-1.5 rounded-lg bg-[var(--accent)] border border-[var(--border)] text-[11px] text-[var(--text-muted)]">
                  <i class="fa-solid fa-car text-[var(--text-muted)]"></i>
                  <span>Recuerda realizar la mantención correspondiente cada 10.000 km.</span>
                </div>
              </div>
              <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                ${cards || '<div class="text-[var(--text-muted)]">No hay vehículos próximos a mantención.</div>'}
              </div>
            </div>
          `;
        }

        function applyListInteractions(baseItems, title) {
          const toggleFiltros = document.getElementById('toggle-filtros');
          const filtrosContainer = document.getElementById('filtros-container');
          const vehiculo = document.getElementById('vehiculo-filter');
          const conductor = document.getElementById('conductor-filter');
          const estado = document.getElementById('estado-filter');
          const fechaFiltro = document.getElementById('fecha-filtro');
          const limpiarFiltros = document.getElementById('limpiar-filtros');
          const limpiarFecha = document.getElementById('limpiar-fecha');
          
          function apply() {
            const v = (vehiculo?.value || '');
            const c = (conductor?.value || '');
            const e = (estado?.value || '');
            const fecha = (fechaFiltro?.value || '');
            
            const filtered = baseItems.filter(viaje => {
              const byV = v === '' || String(viaje.vehiculo) === v;
              const byC = c === '' || String(viaje.creado_por) === c;
              const byE = e === '' || String(viaje.estado) === e;
              
              // Filtro por fecha (solo día, sin hora)
              let byDate = true;
              if (fecha) {
                const fechaViaje = new Date(viaje.creado_en);
                const fechaSeleccionada = new Date(fecha + 'T00:00:00');
                
                const fechaViajeStr = fechaViaje.getFullYear() + '-' + 
                  String(fechaViaje.getMonth() + 1).padStart(2, '0') + '-' + 
                  String(fechaViaje.getDate()).padStart(2, '0');
                const fechaSeleccionadaStr = fechaSeleccionada.getFullYear() + '-' + 
                  String(fechaSeleccionada.getMonth() + 1).padStart(2, '0') + '-' + 
                  String(fechaSeleccionada.getDate()).padStart(2, '0');
                
                byDate = fechaViajeStr === fechaSeleccionadaStr;
              }
              
              return byV && byC && byE && byDate;
            });
            
            const container = document.getElementById('cards-container');
            if (!container) return;
            container.innerHTML = filtered.map(renderCard).join('') || '<div class="text-[var(--text-muted)]">Sin resultados.</div>';
          }
          
          // Toggle de filtros principales
          if (toggleFiltros && filtrosContainer) {
            toggleFiltros.addEventListener('click', function() {
              filtrosContainer.classList.toggle('hidden');
            });
          }
          
          // Limpiar todos los filtros
          if (limpiarFiltros) {
            limpiarFiltros.addEventListener('click', function() {
              if (vehiculo) vehiculo.value = '';
              if (conductor) conductor.value = '';
              if (estado) estado.value = '';
              if (fechaFiltro) fechaFiltro.value = '';
              apply();
            });
          }
          
          // Limpiar fecha
          if (limpiarFecha) {
            limpiarFecha.addEventListener('click', function() {
              if (fechaFiltro) fechaFiltro.value = '';
              apply();
            });
          }
          
          if (vehiculo) vehiculo.addEventListener('change', apply);
          if (conductor) conductor.addEventListener('change', apply);
          if (estado) estado.addEventListener('change', apply);
          if (fechaFiltro) fechaFiltro.addEventListener('change', apply);
        }

        function openRegistrarViaje() {
          modal.classList.remove('hidden');
          document.body.classList.add('overflow-hidden');
          currentStep = 1;
          updateStepDisplay();
        }

        function closeModal() {
          modal.classList.add('hidden');
          document.body.classList.remove('overflow-hidden');
          
          // Reset form completamente
          const form = document.getElementById('form-registrar-viaje');
          if (form) {
            form.reset();
          }
          
          // Reset vehículo custom
          if (vehiculoCustom) {
          vehiculoCustom.classList.add('hidden');
          }
          
          // Reset step indicators
          currentStep = 1;
          updateStepDisplay();
          
          // Reset file buffers
          if (window._fileBuffers && window._fileBuffers['viaje-fotos-input']) {
            window._fileBuffers['viaje-fotos-input'] = [];
          }
          
          // Reset file input
          const fileInput = document.getElementById('viaje-fotos-input');
          if (fileInput) {
            fileInput.value = '';
            fileInput.disabled = false;
          }
          
          // Reset preview
          const preview = document.getElementById('viaje-fotos-preview');
          if (preview) {
            preview.innerHTML = '<div class="text-sm text-[var(--text-muted)]">No hay imágenes seleccionadas</div>';
          }
          
          // Reset counter
          const counter = document.getElementById('viaje-fotos-counter');
          if (counter) {
            counter.classList.add('hidden');
          }
          
          // Limpiar estilos de error
          const inputs = form.querySelectorAll('input, select, textarea');
          inputs.forEach(input => {
            input.style.borderColor = '';
          });
        }

        function updateStepDisplay() {
          const step1 = document.getElementById('step-1');
          const step2 = document.getElementById('step-2');
          const connector1 = document.getElementById('step-connector-1');
          const step1Content = document.getElementById('step-content-1');
          const step2Content = document.getElementById('step-content-2');
          
          // Reset all steps
          [step1, step2].forEach(step => {
            if (step) {
              step.className = 'w-8 h-8 rounded-full flex items-center justify-center text-sm font-medium transition-all duration-300';
              step.querySelector('.step-number').classList.remove('hidden');
              step.querySelector('.step-check').classList.add('hidden');
            }
          });
          
          // Update current step
          if (currentStep === 1) {
            if (step1) {
              step1.classList.add('step-active');
              step1.querySelector('.step-number').classList.remove('hidden');
            }
            if (step2) {
              step2.classList.add('bg-[var(--accent)]', 'text-[var(--text-muted)]', 'border-[var(--border)]');
            }
            if (connector1) {
              connector1.classList.add('bg-[var(--border)]');
              connector1.classList.remove('bg-[var(--primary)]');
            }
          } else if (currentStep === 2) {
            if (step1) {
              step1.classList.add('step-completed');
              step1.querySelector('.step-number').classList.add('hidden');
              step1.querySelector('.step-check').classList.remove('hidden');
            }
            if (step2) {
              step2.classList.add('step-active');
              step2.querySelector('.step-number').classList.remove('hidden');
            }
            if (connector1) {
              connector1.classList.remove('bg-[var(--border)]');
              connector1.classList.add('bg-[var(--primary)]');
            }
          }
          
          // Show/hide step content with smooth transition
          if (step1Content && step2Content) {
            step1Content.classList.toggle('hidden', currentStep !== 1);
            step2Content.classList.toggle('hidden', currentStep !== 2);
          }
        }

        // Event listeners
        if (closeBtn) closeBtn.addEventListener('click', closeModal);
        if (modal) modal.addEventListener('click', function(e) { if (e.target.id === 'overlay-registrar') closeModal(); });

        // Vehículo select
        if (vehiculoSelect) {
          vehiculoSelect.addEventListener('change', function() {
            if (this.value === '__custom__') {
              vehiculoCustom.classList.remove('hidden');
            } else {
              vehiculoCustom.classList.add('hidden');
            }
          });
        }

        // Step navigation con validación mejorada
        if (nextStep1) {
          nextStep1.addEventListener('click', function() {
            const vehiculo = vehiculoSelect.value;
            const vehiculoCustomInput = document.querySelector('input[name="vehiculo_custom"]');
            const vehiculoCustomValue = vehiculoCustomInput ? vehiculoCustomInput.value.trim() : '';
            
            // Validación mejorada con feedback visual
            if (vehiculo === '' && vehiculoCustomValue === '') {
              // Marcar campos con error
              if (vehiculoSelect.value === '') {
                vehiculoSelect.focus();
                vehiculoSelect.style.borderColor = '#ef4444';
                vehiculoSelect.style.backgroundColor = '#fef2f2';
                vehiculoSelect.style.boxShadow = '0 0 0 3px rgba(239, 68, 68, 0.1)';
                setTimeout(() => {
                  vehiculoSelect.style.borderColor = '';
                  vehiculoSelect.style.backgroundColor = '';
                  vehiculoSelect.style.boxShadow = '';
                }, 5000);
              } else if (vehiculoSelect.value === '__custom__' && vehiculoCustomValue === '') {
                vehiculoCustomInput.focus();
                vehiculoCustomInput.style.borderColor = '#ef4444';
                vehiculoCustomInput.style.backgroundColor = '#fef2f2';
                vehiculoCustomInput.style.boxShadow = '0 0 0 3px rgba(239, 68, 68, 0.1)';
                setTimeout(() => {
                  vehiculoCustomInput.style.borderColor = '';
                  vehiculoCustomInput.style.backgroundColor = '';
                  vehiculoCustomInput.style.boxShadow = '';
                }, 5000);
              }
              
              // Mostrar mensaje de error en el modal
              showFieldError('vehiculo-error', 'Debe seleccionar o especificar un vehículo');
              return;
            }
            
            // Limpiar estilos de error
            vehiculoSelect.style.borderColor = '';
            vehiculoSelect.style.backgroundColor = '';
            vehiculoSelect.style.boxShadow = '';
            if (vehiculoCustomInput) {
              vehiculoCustomInput.style.borderColor = '';
              vehiculoCustomInput.style.backgroundColor = '';
              vehiculoCustomInput.style.boxShadow = '';
            }
            
            // Limpiar mensaje de error si existe
            const vehiculoError = document.getElementById('vehiculo-error');
            if (vehiculoError) {
              vehiculoError.remove();
            }
            
            // Transición suave al siguiente paso
            currentStep = 2;
            updateStepDisplay();
          });
        }

        if (prevStep2) {
          prevStep2.addEventListener('click', function() {
            currentStep = 1;
            updateStepDisplay();
          });
        }

        // Validación del paso 2
        if (validateStep2) {
          validateStep2.addEventListener('click', function() {
            const form = document.getElementById('form-registrar-viaje');
            const errors = [];
            
            // Validar campos obligatorios
            const kilometrajeInicial = form.querySelector('input[name="kilometraje_inicial"]');
            const combustible = form.querySelector('select[name="combustible"]');
            const neumaticos = form.querySelector('input[name="neumaticos"]:checked');
            const luces = form.querySelector('input[name="luces"]:checked');
            const frenos = form.querySelector('input[name="frenos"]:checked');
            const pintura = form.querySelector('input[name="pintura"]:checked');
            const documentos = form.querySelector('input[name="documentos"]:checked');
            
            if (!kilometrajeInicial || !kilometrajeInicial.value || parseInt(kilometrajeInicial.value) <= 0) {
              errors.push('kilometraje inicial');
              if (kilometrajeInicial) {
                kilometrajeInicial.style.borderColor = '#ef4444';
                setTimeout(() => kilometrajeInicial.style.borderColor = '', 3000);
              }
            }
            
            if (!combustible || !combustible.value) {
              errors.push('nivel de combustible');
              if (combustible) {
                combustible.style.borderColor = '#ef4444';
                setTimeout(() => combustible.style.borderColor = '', 3000);
              }
            }
            
            if (!neumaticos) errors.push('neumáticos');
            if (!luces) errors.push('luces');
            if (!frenos) errors.push('frenos');
            if (!pintura) errors.push('pintura');
            if (!documentos) errors.push('documentos');
            
            if (errors.length > 0) {
              // Marcar campos con error visual
              if (kilometrajeInicial && (!kilometrajeInicial.value || parseInt(kilometrajeInicial.value) <= 0)) {
                kilometrajeInicial.style.borderColor = '#ef4444';
                kilometrajeInicial.style.backgroundColor = '#fef2f2';
                kilometrajeInicial.style.boxShadow = '0 0 0 3px rgba(239, 68, 68, 0.1)';
                setTimeout(() => {
                  kilometrajeInicial.style.borderColor = '';
                  kilometrajeInicial.style.backgroundColor = '';
                  kilometrajeInicial.style.boxShadow = '';
                }, 5000);
              }
              
              if (combustible && !combustible.value) {
                combustible.style.borderColor = '#ef4444';
                combustible.style.backgroundColor = '#fef2f2';
                combustible.style.boxShadow = '0 0 0 3px rgba(239, 68, 68, 0.1)';
                setTimeout(() => {
                  combustible.style.borderColor = '';
                  combustible.style.backgroundColor = '';
                  combustible.style.boxShadow = '';
                }, 5000);
              }
              
              // Marcar opciones de checklist no seleccionadas
              const checklistOptions = form.querySelectorAll('.checklist-option');
              checklistOptions.forEach(option => {
                const radio = option.querySelector('input[type="radio"]');
                if (radio && !radio.checked) {
                  const name = radio.name;
                  // Verificar si este campo está en la lista de errores
                  const fieldName = name.replace('_', ' ');
                  if (errors.includes(fieldName)) {
                    option.style.borderColor = '#ef4444';
                    option.style.backgroundColor = '#fef2f2';
                    option.style.boxShadow = '0 0 0 2px rgba(239, 68, 68, 0.2)';
                    option.style.transform = 'scale(1.02)';
                    setTimeout(() => {
                      option.style.borderColor = '';
                      option.style.backgroundColor = '';
                      option.style.boxShadow = '';
                      option.style.transform = '';
                    }, 5000);
                  }
                }
              });
              
              // Mostrar mensaje de error en el modal
              showFieldError('checklist-error', 'Completa todos los campos obligatorios: ' + errors.join(', '));
              return;
            }
            
            // Limpiar mensajes de error del checklist si existen
            const checklistError = document.getElementById('checklist-error');
            if (checklistError) {
              checklistError.remove();
            }
            
            // Si todo está bien, abrir modal de revisión
            openReviewModal();
          });
        }

        // Review modal logic
        const reviewModal = document.getElementById('modal-review');
        const closeReview = document.getElementById('close-review');
        const cancelReview = document.getElementById('cancel-review');
        const confirmReview = document.getElementById('confirm-review');
        const reviewContent = document.getElementById('review-content');
        const openReviewBtn = document.querySelector('#step-content-2 button[type="submit"]');
        if (openReviewBtn) {
          openReviewBtn.type = 'button';
          openReviewBtn.id = 'open-review';
        }
        const form = document.getElementById('form-registrar-viaje');
        
        // Función toast mejorada para modales
        function toast(type, msg){ 
          // Verificar si estamos dentro de un modal
          const isInModal = document.querySelector('#modal-registrar-viaje:not(.hidden)') || 
                           document.querySelector('#modal-review:not(.hidden)') ||
                           document.querySelector('#modal-finish:not(.hidden)');
          
          if (isInModal) {
            // Mostrar notificación dentro del modal
            showModalNotification(type, msg);
          } else {
            // Usar Notyf normal fuera del modal
            try { 
              const n = new Notyf({ 
                duration: type === 'error' ? 5000 : 2200, 
                ripple: false, 
                position: { x: 'right', y: 'bottom' }
              }); 
              if (type==='error') n.error(msg); 
              else n.success(msg); 
            } catch(_) {
              // Fallback si Notyf no está disponible
              alert(type === 'error' ? 'ERROR: ' + msg : msg);
            }
          }
        }
        
        // Función para mostrar notificaciones dentro del modal
        function showModalNotification(type, msg) {
          // Remover notificación anterior si existe
          const existing = document.querySelector('.modal-notification');
          if (existing) {
            existing.remove();
          }
          
          // Crear nueva notificación
          const notification = document.createElement('div');
          notification.className = `modal-notification ${type}`;
          notification.textContent = msg;
          
          // Agregar al body
          document.body.appendChild(notification);
          
          // Auto-remover después de 3 segundos
          setTimeout(() => {
            if (notification.parentNode) {
              notification.style.animation = 'slideUp 0.3s ease-out';
              setTimeout(() => {
                if (notification.parentNode) {
                  notification.remove();
                }
              }, 300);
            }
          }, 3000);
        }
        
        // Función para mostrar errores de servidor
        function showServerError(msg) {
          toast('error', 'Error del servidor: ' + msg);
          // También mostrar en el modal de carga si está abierto
          const loadingTitle = document.getElementById('loading-title');
          const loadingSub = document.getElementById('loading-sub');
          if (loadingTitle) loadingTitle.textContent = 'Error';
          if (loadingSub) loadingSub.textContent = msg;
        }
        
        // Verificar si hay mensajes de error del servidor
        <?php if (!empty($msg)): ?>
        showServerError('<?= addslashes($msg) ?>');
        <?php endif; ?>
        
        // Previews de archivos con validación (copiado EXACTO de ordenes_trabajo.php)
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
            
            // Mostrar/ocultar botón de limpiar para viaje-fotos-input
            if (inputId === 'viaje-fotos-input') {
              const clearBtn = document.getElementById('clear-viaje-fotos');
              if (clearBtn) {
                if (count > 0) {
                  clearBtn.classList.remove('hidden');
                } else {
                  clearBtn.classList.add('hidden');
                }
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
                
                const a = document.createElement('div');
                
                const img = document.createElement('img');
                img.src = e.target.result;
                img.alt = file.name;
                img.className = 'w-full aspect-square object-cover';
                a.appendChild(img);
                a.addEventListener('click', function(){
                  try { window.openImageModalFromThumb(out, e.target.result, file.name); } catch(_) {}
                });
                
                // Badge de tamaño
                const sizeDiv = document.createElement('div');
                sizeDiv.className = 'absolute bottom-1 left-1 bg-black/70 text-white text-[9px] px-1.5 py-0.5 rounded';
                sizeDiv.textContent = formatFileSize(file.size);
                
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'absolute top-1 right-1 bg-red-500 text-white rounded-full w-6 h-6 text-xs flex items-center justify-center opacity-100 md:opacity-0 md:group-hover:opacity-100 transition-opacity hover:bg-red-600';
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
            
            // Mostrar área de estado si estamos en el modal
            const statusArea = document.getElementById(inputId.replace('-input', '-status'));
            const statusText = document.getElementById(inputId.replace('-input', '-status-text'));
            
            if (incoming.length > 0) {
              if (statusArea && statusText) {
                statusArea.classList.remove('hidden');
                statusText.textContent = `Procesando ${incoming.length} imagen(es)...`;
              } else {
                toast('success', `Seleccionadas ${incoming.length} imagen(es) desde la galería`);
              }
            }
            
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
                if (statusArea && statusText) {
                  statusText.textContent = `Solo puedes agregar ${allowed} imagen(es) más. Máximo ${MAX_FILES} imágenes.`;
                  statusArea.className = statusArea.className.replace('bg-[var(--accent)]', 'bg-red-50 border-red-200');
                } else {
                  toast('error', `Solo puedes agregar ${allowed} imagen(es) más. Máximo ${MAX_FILES} imágenes.`);
                }
                window._fileBuffers[inputId] = current.concat(validFiles.slice(0, allowed));
              } else {
                if (statusArea && statusText) {
                  statusText.textContent = `Ya alcanzaste el límite de ${MAX_FILES} imágenes. Limpia la selección para agregar nuevas.`;
                  statusArea.className = statusArea.className.replace('bg-[var(--accent)]', 'bg-red-50 border-red-200');
                } else {
                  toast('error', `Ya alcanzaste el límite de ${MAX_FILES} imágenes. Limpia la selección para agregar nuevas.`);
                }
              }
            } else {
              window._fileBuffers[inputId] = current.concat(validFiles);
            }
            
            // Mostrar errores si hay
            if (errors.length > 0) {
              if (statusArea && statusText) {
                statusText.textContent = `${errors.length} error(es) encontrado(s)`;
                statusArea.className = statusArea.className.replace('bg-[var(--accent)]', 'bg-red-50 border-red-200');
                errors.forEach(err => toast('error', err));
              } else {
                errors.forEach(err => toast('error', err));
              }
            }
            
            // Mostrar confirmación de imágenes válidas
            if (validFiles.length > 0) {
              if (statusArea && statusText) {
                statusText.textContent = `${validFiles.length} imagen(es) válida(s) agregada(s)`;
                statusArea.className = statusArea.className.replace('bg-red-50 border-red-200', 'bg-green-50 border-green-200');
                // Ocultar después de 2 segundos
                setTimeout(() => {
                  if (statusArea) statusArea.classList.add('hidden');
                }, 2000);
              } else {
                toast('success', `${validFiles.length} imagen(es) válida(s) agregada(s)`);
              }
            }
            
            const dt = new DataTransfer();
            window._fileBuffers[inputId].forEach(f=>dt.items.add(f));
            inp.files = dt.files;
            render();
          });
          
          render();
        }
        
        // Configurar previews inmediatamente
        console.log('Configurando previews...');
        console.log('viaje-fotos-input:', document.getElementById('viaje-fotos-input'));
        console.log('viaje-fotos-preview:', document.getElementById('viaje-fotos-preview'));
        console.log('edit-fotos-input:', document.getElementById('edit-fotos-input'));
        console.log('edit-fotos-preview:', document.getElementById('edit-fotos-preview'));
        
        // Configurar preview para el input de fotos
        setupFilePreview('viaje-fotos-input', 'viaje-fotos-preview');
        
        // Configurar preview para el input de fotos de edición
        setupFilePreview('edit-fotos-input', 'edit-fotos-preview');
        
        // Botón para limpiar selección de fotos
        const clearFotosBtn = document.getElementById('clear-viaje-fotos');
        if (clearFotosBtn) {
          clearFotosBtn.addEventListener('click', function() {
            // Limpiar buffer de archivos
            if (window._fileBuffers && window._fileBuffers['viaje-fotos-input']) {
              window._fileBuffers['viaje-fotos-input'] = [];
            }
            
            // Limpiar input
            const fileInput = document.getElementById('viaje-fotos-input');
            if (fileInput) {
              fileInput.value = '';
            }
            
            // Limpiar preview
            const preview = document.getElementById('viaje-fotos-preview');
            if (preview) {
              preview.innerHTML = '<div class="text-sm text-[var(--text-muted)]">No hay imágenes seleccionadas</div>';
            }
            
            // Ocultar botón
            clearFotosBtn.classList.add('hidden');
            
            // Actualizar contador
            const counter = document.getElementById('viaje-fotos-counter');
            if (counter) {
              counter.classList.add('hidden');
            }
            
            toast('success', 'Selección de imágenes limpiada');
          });
        }
        function buildReviewHtml() {
          const vehiculo = vehiculoSelect.value !== '__custom__' && vehiculoSelect.value !== '' ? vehiculoSelect.options[vehiculoSelect.selectedIndex].text : (document.querySelector('input[name="vehiculo_custom"]').value || '—');
          const ki = document.querySelector('input[name="kilometraje_inicial"]').value || '—';
          const combustible = (document.querySelector('select[name="combustible"]').value || '—');
          function val(name){ const el = form.querySelector(`input[name="${name}"]:checked`); return el ? el.value : '—'; }
          const ne = val('neumaticos');
          const lu = val('luces');
          const fr = val('frenos');
          const pi = val('pintura');
          const doc = val('documentos');
          const nd = (form.querySelector('textarea[name="notas_danos"]').value || '').trim();
          const og = (form.querySelector('textarea[name="observacion_general"]').value || '').trim();
          const files = window._fileBuffers && window._fileBuffers['viaje-fotos-input'] ? window._fileBuffers['viaje-fotos-input'] : [];
          const fotosCount = files.length;
          
          function getStatusIcon(status) {
            if (status === 'ok' || status === 'al_dia') return '✅';
            if (status === 'atencion' || status === 'por_vencer') return '⚠️';
            if (status === 'critico' || status === 'vencido') return '❌';
            return '❓';
          }
          
          function getStatusText(status) {
            if (status === 'ok') return 'OK';
            if (status === 'atencion') return 'Atención';
            if (status === 'critico') return 'Crítico';
            if (status === 'al_dia') return 'Al día';
            if (status === 'por_vencer') return 'Por vencer';
            if (status === 'vencido') return 'Vencido';
            return status;
          }
          
          return `
            <!-- Información básica -->
            <div class="space-y-1 bg-[var(--card)] rounded-lg p-3 border border-[var(--border)]">
              <div class="flex justify-between items-center py-1">
                <span class="text-xs text-[var(--text-muted)]">Vehículo</span>
                <span class="text-sm font-medium text-[var(--text)]">${vehiculo}</span>
            </div>
              <div class="flex justify-between items-center py-1">
                <span class="text-xs text-[var(--text-muted)]">Kilometraje</span>
                <span class="text-sm font-medium text-[var(--text)]">${ki} km</span>
              </div>
              <div class="flex justify-between items-center py-1">
                <span class="text-xs text-[var(--text-muted)]">Combustible</span>
                <span class="text-sm font-medium text-[var(--text)]">${combustible}</span>
              </div>
            </div>

            <!-- Checklist de seguridad -->
            <div class="space-y-2">
              <div class="text-xs text-[var(--text-muted)] font-medium">Checklist de seguridad</div>
              <div class="grid grid-cols-2 gap-2">
                <div class="bg-[var(--card)] rounded-lg p-3 border border-[var(--border)] text-center">
                  <div class="text-xs text-[var(--text-muted)] mb-1">Neumáticos</div>
                  <div class="flex items-center justify-center gap-1">
                    <span class="text-lg">${getStatusIcon(ne)}</span>
                    <span class="text-sm font-medium text-[var(--text)]">${getStatusText(ne)}</span>
                  </div>
                </div>
                <div class="bg-[var(--card)] rounded-lg p-3 border border-[var(--border)] text-center">
                  <div class="text-xs text-[var(--text-muted)] mb-1">Luces</div>
                  <div class="flex items-center justify-center gap-1">
                    <span class="text-lg">${getStatusIcon(lu)}</span>
                    <span class="text-sm font-medium text-[var(--text)]">${getStatusText(lu)}</span>
                  </div>
                </div>
                <div class="bg-[var(--card)] rounded-lg p-3 border border-[var(--border)] text-center">
                  <div class="text-xs text-[var(--text-muted)] mb-1">Frenos</div>
                  <div class="flex items-center justify-center gap-1">
                    <span class="text-lg">${getStatusIcon(fr)}</span>
                    <span class="text-sm font-medium text-[var(--text)]">${getStatusText(fr)}</span>
                  </div>
                </div>
                <div class="bg-[var(--card)] rounded-lg p-3 border border-[var(--border)] text-center">
                  <div class="text-xs text-[var(--text-muted)] mb-1">Pintura</div>
                  <div class="flex items-center justify-center gap-1">
                    <span class="text-lg">${getStatusIcon(pi)}</span>
                    <span class="text-sm font-medium text-[var(--text)]">${getStatusText(pi)}</span>
                  </div>
                </div>
                <div class="bg-[var(--card)] rounded-lg p-3 border border-[var(--border)] text-center col-span-2">
                  <div class="text-xs text-[var(--text-muted)] mb-1">Documentos</div>
                  <div class="flex items-center justify-center gap-1">
                    <span class="text-lg">${getStatusIcon(doc)}</span>
                    <span class="text-sm font-medium text-[var(--text)]">${getStatusText(doc)}</span>
                  </div>
                </div>
              </div>
            </div>

            ${nd ? `
            <div class="py-1 bg-[var(--card)] rounded-lg p-3 border border-[var(--border)]">
              <span class="text-xs text-[var(--text-muted)]">Notas de daños</span>
              <p class="text-xs text-[var(--text)] mt-1">${nd}</p>
            </div>
            ` : ''}

            ${og ? `
            <div class="py-1 bg-[var(--card)] rounded-lg p-3 border border-[var(--border)]">
              <span class="text-xs text-[var(--text-muted)]">Observación</span>
              <p class="text-xs text-[var(--text)] mt-1">${og}</p>
            </div>
            ` : ''}

            ${fotosCount ? `
            <div class="flex items-center justify-between py-1 bg-[var(--card)] rounded-lg p-3 border border-[var(--border)]">
              <span class="text-xs text-[var(--text-muted)]">Imágenes</span>
              <span class="text-xs font-medium text-green-500">${fotosCount} archivo${fotosCount !== 1 ? 's' : ''} listo${fotosCount !== 1 ? 's' : ''} para guardar</span>
            </div>
            ` : `
            <div class="flex items-center justify-between py-1 bg-[var(--card)] rounded-lg p-3 border border-[var(--border)]">
              <span class="text-xs text-[var(--text-muted)]">Imágenes</span>
              <span class="text-xs font-medium text-[var(--text-muted)]">Sin imágenes</span>
            </div>
            `}
          `;
        }
        function openReviewModal() { 
          reviewContent.innerHTML = buildReviewHtml(); 
          reviewModal.classList.remove('hidden');
          // Ocultar el modal de registrar viaje
          modal.classList.add('hidden');
        }
        function closeReviewModal() { 
          reviewModal.classList.add('hidden');
          // Volver a mostrar el modal de registrar viaje
          modal.classList.remove('hidden');
        }
        const openReviewEl = document.getElementById('open-review');
        if (openReviewEl) openReviewEl.addEventListener('click', openReviewModal);
        if (closeReview) closeReview.addEventListener('click', closeReviewModal);
        if (cancelReview) cancelReview.addEventListener('click', function() {
          closeReviewModal();
          // Volver al paso 2 del formulario
          currentStep = 2;
          updateStepDisplay();
        });
        const overlayReview = document.getElementById('overlay-review');
        if (overlayReview) overlayReview.addEventListener('click', closeReviewModal);
        if (confirmReview) confirmReview.addEventListener('click', function(){
          reviewModal.classList.add('hidden');
          const overlay = document.getElementById('loading-overlay');
          const title = document.getElementById('loading-title');
          const sub = document.getElementById('loading-sub');
          const icon = document.getElementById('loading-icon');
          if (overlay && title){
            overlay.classList.remove('hidden');
            title.textContent = 'Guardando viaje...';
            if (sub) sub.textContent = 'Por favor espera';
            if (icon) icon.style.display = 'none';
            const spinner = overlay.querySelector('svg'); if (spinner) spinner.style.display = '';
          }
          const createInputId = 'viaje-fotos-input';
          const files = window._fileBuffers && window._fileBuffers[createInputId] ? window._fileBuffers[createInputId] : [];
          // Usar AJAX para submit, para mostrar errores si ocurren
          if (files.length > 0) {
            let loaded = 0;
            let base64imgs = [];
            files.forEach((file, idx) => {
              const reader = new FileReader();
              reader.onload = function(e) {
                base64imgs[idx] = e.target.result;
                loaded++;
                if (loaded === files.length) {
                  submitWithAjax(base64imgs);
                }
              };
              reader.readAsDataURL(file);
            });
          } else {
            submitWithAjax([]);
          }
          function submitWithAjax(base64imgs) {
            // Preparo formdata igual que un submit real
            const fd = new FormData(form);
            fd.delete('imagenes_base64');
            if (base64imgs && base64imgs.length > 0) {
              fd.append('imagenes_base64', JSON.stringify(base64imgs));
            }
            // Agregar marcador de ajax
            fd.append('__ajax', '1');
            fetch('viajes.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }})
            .then(async r => {
              const text = await r.text();
              let json = null;
              try { json = JSON.parse(text); } catch (e) { /* puede que no sea json */ }
              if (r.ok && json && json.ok && json.id) {
                window.location.href = 'viajes.php?tab=detalle&id=' + encodeURIComponent(json.id) + '&created=1';
              } else {
                // Mensaje para móvil
                let msg = 'Ocurrió un error al guardar el viaje.';
                if (json && json.msg) msg += '\n\nMotivo: ' + json.msg;
                else if (typeof text === 'string' && text.trim().length > 0) msg += '\n\nMotivo: ' + text.trim();
                msg += '\n\nIntenta de nuevo o revisa el tamaño de tus imágenes.';
                if (overlay) overlay.classList.add('hidden');
                setTimeout(function(){
                  // Notyf sólo si existe, pero en móvil SIEMPRE alert
                  if (typeof Notyf === 'function') {
                    try { new Notyf({ duration: 4500, ripple: false, position: { x: 'right', y: 'bottom' }}).error(msg); } catch(_){ alert(msg); }
                  } else {
                    alert(msg);
                  }
                  // Siempre alert para móvil
                  if (/Mobi|Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
                    alert(msg);
                  }
                  modal.classList.remove('hidden');
                  document.body.classList.add('overflow-hidden');
                }, 10);
              }
            })
            .catch(err => {
              if (overlay) overlay.classList.add('hidden');
              setTimeout(function(){
                let msg = 'Error de red o límite superado. Intenta subir menos fotos o usa imágenes de menor tamaño.';
                if (typeof Notyf === 'function') {
                  try { new Notyf({ duration: 4500, ripple: false, position: { x: 'right', y: 'bottom' }}).error(msg); } catch(_){ alert(msg); }
                } else {
                  alert(msg);
                }
                // Siempre alert para móvil
                if (/Mobi|Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
                  alert(msg);
                }
                modal.classList.remove('hidden');
                document.body.classList.add('overflow-hidden');
              }, 10);
            });
          }
        });

        // Modal finalizar viaje desde listado
        const finishModal = document.getElementById('modal-finish');
        const closeFinish = document.getElementById('close-finish');
        const cancelFinish = document.getElementById('cancel-finish');
        const overlayFinish = document.getElementById('overlay-finish');
        const finishForm = document.getElementById('finish-form-modal');
        const finishId = document.getElementById('finish-id');
        const finishKm = document.getElementById('finish-km');
        const finishHelp = document.getElementById('finish-help');

        function openFinishModal(id, ki) {
          finishId.value = String(id);
          finishKm.value = '';
          finishKm.min = ki > 0 ? String(ki + 1) : '';
          finishHelp.textContent = ki > 0 ? `Debe ser mayor a ${Number(ki).toLocaleString()} km` : '';
          finishModal.classList.remove('hidden');
          document.body.classList.add('overflow-hidden');
        }
        function closeFinishModal() {
          finishModal.classList.add('hidden');
          document.body.classList.remove('overflow-hidden');
        }
        if (closeFinish) closeFinish.addEventListener('click', closeFinishModal);
        if (cancelFinish) cancelFinish.addEventListener('click', closeFinishModal);
        if (overlayFinish) overlayFinish.addEventListener('click', closeFinishModal);

        document.addEventListener('click', function(e){
          const btn = e.target.closest('[data-open-finish]');
          if (!btn) return;
          const id = btn.getAttribute('data-open-finish');
          const item = viajesActivos.find(v => String(v.id) === String(id));
          const ki = item ? Number(item.kilometraje_inicial) : 0;
          openFinishModal(id, ki);
        });

        if (finishForm) {
          finishForm.addEventListener('submit', function(e){
            e.preventDefault();
            const id = finishId.value;
            const kf = finishKm.value;
            if (!id || !kf) return;
            const fd = new FormData();
            fd.append('__action', 'finish_viaje');
            fd.append('__ajax', '1');
            fd.append('id', id);
            fd.append('kilometraje_final', kf);
            // Mostrar overlay de finalizando con spinner
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Finalizando viaje...';
              if (sub) sub.textContent = 'Por favor espera';
              if (icon) icon.style.display = 'none';
              // Mostrar spinner inicialmente
              const spinner = overlay.querySelector('svg');
              if (spinner) spinner.style.display = '';
            }
            
            fetch('viajes.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
              .then(r => r.json()).then(j => {
                if (j && j.ok) {
                  // Cambiar a mensaje de éxito
                  if (overlay && title){
                    title.textContent = 'Viaje finalizado correctamente';
                    if (sub) sub.textContent = 'Redirigiendo...';
                    if (icon) icon.style.display = '';
                    // Ocultar spinner y mostrar ícono de éxito
                    const spinner = overlay.querySelector('svg');
                    if (spinner) spinner.style.display = 'none';
                  }
                  
                  const idx = viajesActivos.findIndex(v => String(v.id) === String(id));
                  if (idx >= 0) {
                    const v = viajesActivos.splice(idx, 1)[0];
                    v.estado = 'completado';
                    v.kilometraje_final = Number(kf);
                    v.completado_en = new Date().toISOString();
                    viajesRegistrados.unshift(v);
                  }
                  closeFinishModal();
                  
                  // Ocultar overlay después de 2 segundos y redirigir al detalle
                  setTimeout(function(){
                    if (overlay) overlay.classList.add('hidden');
                    window.location.href = 'viajes.php?tab=detalle&id=' + id;
                  }, 2000);
                } else {
                  try { new Notyf({ duration: 2500, ripple: false, position: { x: 'right', y: 'bottom' }}).error('No se pudo finalizar el viaje'); } catch(_) {}
                }
              }).catch(() => {
                try { new Notyf({ duration: 2500, ripple: false, position: { x: 'right', y: 'bottom' }}).error('Error de conexión'); } catch(_) {}
              });
          });
        }

        // Detalle modal eliminado: usar link en el título

        // Manejar formulario de finalizar viaje desde detalle
        const finishFormDetail = document.getElementById('finish-form');
        if (finishFormDetail) {
          finishFormDetail.addEventListener('submit', function(e){
            e.preventDefault();
            
            // Mostrar overlay de finalizando
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Finalizando viaje...';
              if (sub) sub.textContent = 'Por favor espera';
              if (icon) icon.style.display = 'none';
              // Mostrar spinner inicialmente
              const spinner = overlay.querySelector('svg');
              if (spinner) spinner.style.display = '';
            }
            
            // Crear FormData y agregar flag AJAX
            const formData = new FormData(finishFormDetail);
            formData.append('__ajax', '1');
            
            fetch('viajes.php', { 
              method: 'POST', 
              body: formData,
              headers: {
                'X-Requested-With': 'XMLHttpRequest'
              }
            })
              .then(r => r.json()).then(j => {
                if (j && j.ok) {
                  // Mostrar overlay de éxito
                  if (overlay && title){
                    title.textContent = 'Viaje finalizado correctamente';
                    if (sub) sub.textContent = 'Redirigiendo...';
                    if (icon) icon.style.display = '';
                    // Ocultar spinner y mostrar ícono de éxito
                    const spinner = overlay.querySelector('svg');
                    if (spinner) spinner.style.display = 'none';
                  }
                  
                  // Ocultar overlay después de 2 segundos y recargar página para mostrar el viaje completado
                  setTimeout(function(){
                    if (overlay) overlay.classList.add('hidden');
                    window.location.reload();
                  }, 2000);
                } else {
                  // Ocultar overlay y mostrar error
                  if (overlay) overlay.classList.add('hidden');
                  try { new Notyf({ duration: 2500, ripple: false, position: { x: 'right', y: 'bottom' }}).error('No se pudo finalizar el viaje'); } catch(_) {}
                }
              }).catch(() => {
                // Ocultar overlay y mostrar error
                if (overlay) overlay.classList.add('hidden');
                try { new Notyf({ duration: 2500, ripple: false, position: { x: 'right', y: 'bottom' }}).error('Error de conexión'); } catch(_) {}
              });
          });
        }

        // Global functions
        window.openRegistrarViaje = openRegistrarViaje;
        window.openImageModalFromThumb = function(el, src, alt){
          // Construir la galería desde el contenedor más cercano con data-gallery
          const container = el && el.closest('[data-gallery]') ? el.closest('[data-gallery]') : null;
          const items = [];
          if (container) {
            const imgs = container.querySelectorAll('img');
            imgs.forEach(im => items.push({ src: im.getAttribute('src'), alt: im.getAttribute('alt') || '' }));
          }
          // Fallback: solo la imagen actual
          if (!items.length) items.push({ src, alt: alt || '' });
          // Encontrar índice actual
          let index = items.findIndex(i => i.src === src);
          if (index < 0) index = 0;
          openImageModalWithList(items, index);
        };
        function openImageModalWithList(items, index){
          window._imageModalState = { items: items || [], index: index || 0 };
          updateImageModal();
          const modal = document.getElementById('modal-image-viewer');
          if (modal) modal.classList.remove('hidden');
          document.body.classList.add('overflow-hidden');
        }
        function updateImageModal(){
          const state = window._imageModalState || { items: [], index: 0 };
          const img = document.getElementById('image-viewer-src');
          if (!img || !state.items.length) return;
          const item = state.items[state.index];
          img.src = item.src || '';
          img.alt = item.alt || '';
        }
        function navImageModal(dir){
          const state = window._imageModalState || { items: [], index: 0 };
          if (!state.items.length) return;
          const len = state.items.length;
          state.index = (state.index + (dir === 'next' ? 1 : -1) + len) % len;
          window._imageModalState = state;
          updateImageModal();
        }
        (function(){
          const modal = document.getElementById('modal-image-viewer');
          const closeBtn = document.getElementById('close-image-viewer');
          const overlay = document.getElementById('overlay-image-viewer');
          const prevBtn = document.getElementById('image-prev');
          const nextBtn = document.getElementById('image-next');
          const root = document.getElementById('image-viewer-root');
          const frame = document.getElementById('image-viewer-frame');
          function close(){ if (modal) modal.classList.add('hidden'); document.body.classList.remove('overflow-hidden'); }
          if (closeBtn) closeBtn.addEventListener('click', close);
          if (overlay) overlay.addEventListener('click', close);
          // Cerrar al hacer clic en cualquier área fuera de la imagen/frame
          if (root) root.addEventListener('click', function(e){
            // Cerrar en cualquier clic fuera de la imagen
            const clickedInsideFrame = frame && frame.contains(e.target);
            const clickedImage = (e.target && e.target.id === 'image-viewer-src');
            const clickedClose = (e.target && (e.target.id === 'close-image-viewer' || e.target.closest && e.target.closest('#close-image-viewer')));
            if (!clickedInsideFrame) {
              close();
            } else if (clickedInsideFrame && !clickedImage && !clickedClose) {
              // Clic en el marco/padding: cerrar también
              close();
            }
          });
          // Evitar cierre cuando se hace clic en flechas (navegación)
          if (prevBtn) prevBtn.addEventListener('click', function(e){ e.stopPropagation(); navImageModal('prev'); });
          if (nextBtn) nextBtn.addEventListener('click', function(e){ e.stopPropagation(); navImageModal('next'); });
          // Navegación con teclado
          document.addEventListener('keydown', function(e){
            if (!modal || modal.classList.contains('hidden')) return;
            if (e.key === 'ArrowLeft') { navImageModal('prev'); }
            if (e.key === 'ArrowRight') { navImageModal('next'); }
            if (e.key === 'Escape') { close(); }
          });
        })();
        window.showViajesActivos = function() {
          dynamic.innerHTML = renderActivosUber(viajesActivos);
          // Reusar apertura de finalizar viaje desde listado
        };
        window.showViajesRegistrados = function() {
          // Los registrados ya llegan con estado "completado"; permitimos filtrar también
          dynamic.innerHTML = renderListado('Viajes Registrados', viajesRegistrados);
          applyListInteractions(viajesRegistrados, 'Viajes Registrados');
        };
        window.showMantenciones = function() {
          dynamic.innerHTML = renderMantenciones(mantenciones);
        };

        // Función para mostrar logs de infracciones de velocidad
        window.showLogsInfracciones = function() {
          const html = `
            <div class="deep-ui-card p-6">
              <div class="mb-4">
                <h3 class="text-lg font-semibold mb-2">Logs de Infracciones de Velocidad</h3>
                <p class="text-sm text-[var(--text-muted)]">Consulta las infracciones de velocidad registradas desde Wialon</p>
              </div>
              
              <div class="space-y-4 mb-4">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                  <div>
                    <label class="block text-sm font-medium mb-2 text-[var(--text)]">Recurso</label>
                    <select id="wialon-res" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                      <option value="">Cargando...</option>
                    </select>
                  </div>
                  <div>
                    <label class="block text-sm font-medium mb-2 text-[var(--text)]">Plantilla</label>
                    <select id="wialon-templ" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                      <option value="">Seleccione recurso primero</option>
                    </select>
                  </div>
                  <div>
                    <label class="block text-sm font-medium mb-2 text-[var(--text)]">Unidad</label>
                    <select id="wialon-units" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                      <option value="">Cargando...</option>
                    </select>
                  </div>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                  <div>
                    <label class="block text-sm font-medium mb-2 text-[var(--text)]">Período</label>
                    <select id="wialon-interval" class="w-full pl-3 pr-3 py-2.5 rounded-xl bg-[var(--accent)] border-0 text-sm">
                      <option value="86400">Último día</option>
                      <option value="604800">Última semana</option>
                      <option value="2592000">Último mes</option>
                    </select>
                  </div>
                  <div class="flex items-end gap-2">
                    <button id="wialon-exec-btn" class="deep-ui-button px-4 py-2.5 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)] hover:bg-[var(--primary)] hover:text-white transition-colors flex-1">
                      <i class="fa-solid fa-play mr-2"></i>Ejecutar reporte
                    </button>
                    <button id="wialon-clear-btn" class="deep-ui-button px-4 py-2.5 rounded-xl hover:bg-[var(--accent)] transition-colors">
                      <i class="fa-solid fa-trash"></i>
                    </button>
                  </div>
                </div>
              </div>
              
              <div id="wialon-log" class="mt-4 space-y-2">
                <div class="p-3 rounded-lg bg-[var(--accent)] border border-[var(--border)] text-sm text-[var(--text)] flex items-center gap-2">
                  <svg class="animate-spin h-4 w-4 text-[var(--primary)]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                  </svg>
                  <span>Conectando a API Wialon...</span>
                </div>
              </div>
            </div>
          `;
          dynamic.innerHTML = html;
          
          // Agregar event listeners después de crear el HTML
          setTimeout(function() {
            const execBtn = document.getElementById('wialon-exec-btn');
            const clearBtn = document.getElementById('wialon-clear-btn');
            const resSelect = document.getElementById('wialon-res');
            
            if (execBtn) {
              execBtn.addEventListener('click', executeWialonReport);
            }
            if (clearBtn) {
              clearBtn.addEventListener('click', function() {
                const logDiv = document.getElementById('wialon-log');
                if (logDiv) logDiv.innerHTML = '';
                clearWialonReportResult();
              });
            }
            // Inicializar Wialon (el evento change se agregará después del login)
            initWialonLogs();
          }, 100);
        };

        // Funciones para Wialon Logs
        function msgLogs(text) {
          const logDiv = document.getElementById('wialon-log');
          if (logDiv) {
            const msgDiv = document.createElement('div');
            msgDiv.className = 'p-3 rounded-lg bg-[var(--accent)] border border-[var(--border)] text-sm text-[var(--text)]';
            msgDiv.innerHTML = text;
            logDiv.insertBefore(msgDiv, logDiv.firstChild);
          }
        }

        // Función init exactamente como test.js - se ejecuta después del login exitoso
        function initWialonData() {
          // Especificar qué tipo de datos se deben retornar (exactamente como test.js)
          const res_flags = wialon.item.Item.dataFlag.base | wialon.item.Resource.dataFlag.reports;
          const unit_flags = wialon.item.Item.dataFlag.base;
          
          const sess = wialon.core.Session.getInstance(); // obtener instancia de la sesión actual
          sess.loadLibrary("resourceReports"); // cargar librería de reportes
          
          // Cargar items a la sesión actual (exactamente como test.js)
          sess.updateDataFlags(
            [
              {type: "type", data: "avl_resource", flags: res_flags, mode: 0},
              {type: "type", data: "avl_unit", flags: unit_flags, mode: 0}
            ],
            function (code) {
              // Si hay error, mostrar mensaje (exactamente como test.js)
              if (code) {
                msgLogs('<span class="text-red-500">Error: ' + wialon.core.Errors.getErrorText(code) + '</span>');
                return;
              }

              // Limpiar cualquier mensaje de "Conectando..." que quede
              const logDiv = document.getElementById('wialon-log');
              if (logDiv) {
                const connectingMsg = Array.from(logDiv.children).find(child => 
                  child.textContent && child.textContent.includes('Conectando')
                );
                if (connectingMsg) {
                  connectingMsg.remove();
                }
              }

              // Obtener recursos cargados (exactamente como test.js)
              const res = sess.getItems("avl_resource");
              const resSelect = document.getElementById('wialon-res');
              if (!res || !res.length) {
                if (resSelect) resSelect.innerHTML = '<option value="">No se encontraron recursos</option>';
                msgLogs('<span class="text-yellow-500">No se encontraron recursos</span>');
                return;
              }

              // Llenar select de recursos (exactamente como test.js)
              if (resSelect) {
                resSelect.innerHTML = '<option value="">Seleccionar recurso...</option>';
                for (let i = 0; i < res.length; i++) {
                  const option = document.createElement('option');
                  option.value = res[i].getId();
                  option.textContent = res[i].getName();
                  resSelect.appendChild(option);
                }
              }

              // Actualizar lista de plantillas (exactamente como test.js)
              getWialonTemplates();
              
              // Vincular evento change al select de recursos (exactamente como test.js)
              if (resSelect) {
                resSelect.addEventListener('change', getWialonTemplates);
              }

              // Obtener unidades cargadas (exactamente como test.js)
              const units = sess.getItems("avl_unit");
              const unitsSelect = document.getElementById('wialon-units');
              if (!units || !units.length) {
                if (unitsSelect) unitsSelect.innerHTML = '<option value="">No se encontraron unidades</option>';
                msgLogs('<span class="text-yellow-500">No se encontraron unidades</span>');
                return;
              }

              // Llenar select de unidades (exactamente como test.js)
              if (unitsSelect) {
                unitsSelect.innerHTML = '<option value="">Seleccionar unidad...</option>';
                for (let i = 0; i < units.length; i++) {
                  const option = document.createElement('option');
                  option.value = units[i].getId();
                  option.textContent = units[i].getName();
                  unitsSelect.appendChild(option);
                }
              }
            }
          );
        }

        function initWialonLogs() {
          // Inicializar sesión (exactamente como test.js)
          wialon.core.Session.getInstance().initSession("https://hst-api.wialon.com");
          
          // Intentar login con token (exactamente como test.js)
          wialon.core.Session.getInstance().loginToken("d22f132a564192875dd37bcc7f08c87a23D7C4261B3F62D7DA685CFE7B9020163FD477DA", "",
            function (code) {
              // Limpiar mensaje de "Conectando..." cuando se complete la autenticación
              const logDiv = document.getElementById('wialon-log');
              if (logDiv) {
                // Buscar y eliminar el mensaje de "Conectando..."
                const connectingMsg = Array.from(logDiv.children).find(child => 
                  child.textContent && child.textContent.includes('Conectando')
                );
                if (connectingMsg) {
                  connectingMsg.remove();
                }
                // Si no hay más mensajes, limpiar todo
                if (logDiv.children.length === 0) {
                  logDiv.innerHTML = '';
                }
              }

              // Si hay error, mostrar mensaje (exactamente como test.js)
              if (code) {
                msgLogs('<span class="text-red-500">Error: ' + wialon.core.Errors.getErrorText(code) + '</span>');
                return;
              }

              // Si el login es exitoso, ejecutar init (exactamente como test.js)
              // No mostrar mensaje de éxito, solo continuar silenciosamente
              initWialonData();
            }
          );
        }

        function getWialonTemplates() {
          const resSelect = document.getElementById('wialon-res');
          const templSelect = document.getElementById('wialon-templ');
          const execBtn = document.getElementById('wialon-exec-btn');
          
          if (!resSelect || !templSelect) return;
          
          // Limpiar y agregar primer   elemento vacío (similar a test.js)
          templSelect.innerHTML = '<option value="">Seleccionar plantilla...</option>';
          
          const sess = wialon.core.Session.getInstance();
          const res = sess.getItem(resSelect.value);
          
          if (!res) {
            templSelect.innerHTML = '<option value="">Seleccione un recurso</option>';
            return;
          }

          // Verificar permisos de usuario para ejecutar reportes (similar a test.js)
          if (!wialon.util.Number.and(res.getUserAccess(), wialon.item.Item.accessFlag.execReports)) {
            if (execBtn) execBtn.disabled = true;
            msgLogs('<span class="text-red-500">No tiene permisos suficientes para ejecutar reportes</span>');
            templSelect.innerHTML = '<option value="">Sin permisos</option>';
            return;
          }

          if (execBtn) execBtn.disabled = false;
          
          // Obtener plantillas de reportes del recurso (similar a test.js)
          const templ = res.getReports();
          
          for (let i in templ) {
            if (templ[i].ct != "avl_unit") continue; // Saltar plantillas que no son de unidades
            const option = document.createElement('option');
            option.value = templ[i].id;
            option.textContent = templ[i].n;
            templSelect.appendChild(option);
          }
        }

        function executeWialonReport() {
          const resSelect = document.getElementById('wialon-res');
          const templSelect = document.getElementById('wialon-templ');
          const unitsSelect = document.getElementById('wialon-units');
          const intervalSelect = document.getElementById('wialon-interval');
          const execBtn = document.getElementById('wialon-exec-btn');
          
          if (!resSelect || !templSelect || !unitsSelect || !intervalSelect) return;
          
          const id_res = resSelect.value;
          const id_templ = templSelect.value;
          const id_unit = unitsSelect.value;
          const time = intervalSelect.value;
          
          if (!id_res) {
            msgLogs('<span class="text-red-500">Seleccione un recurso</span>');
            return;
          }
          if (!id_templ) {
            msgLogs('<span class="text-red-500">Seleccione una plantilla de reporte</span>');
            return;
          }
          if (!id_unit) {
            msgLogs('<span class="text-red-500">Seleccione una unidad</span>');
            return;
          }

          const sess = wialon.core.Session.getInstance();
          const res = sess.getItem(id_res);
          const to = sess.getServerTime();
          const from = to - parseInt(time, 10);
          const interval = {
            "from": from,
            "to": to,
            "flags": wialon.item.MReport.intervalFlag.absolute
          };
          
          const template = res.getReport(id_templ);
          if (execBtn) execBtn.disabled = true;
          
          msgLogs('<span class="text-blue-500">Ejecutando reporte...</span>');

          res.execReport(template, id_unit, 0, interval,
            function(code, data) {
              if (execBtn) execBtn.disabled = false;
              if (code) {
                msgLogs('<span class="text-red-500">Error: ' + wialon.core.Errors.getErrorText(code) + '</span>');
                return;
              }
              if (!data.getTables().length) {
                msgLogs('<span class="text-yellow-500"><b>No se generaron datos</b></span>');
                return;
              }
              showWialonReportResult(data);
            }
          );
        }

        function showWialonReportResult(result) {
          const tables = result.getTables();
          if (!tables) return;
          
          for (let i = 0; i < tables.length; i++) {
            const html = '<div class="mb-4"><b class="text-lg text-[var(--text)]">' + tables[i].label + '</b><div class="mt-2 overflow-x-auto"><table class="w-full border-collapse border border-[var(--border)]">';
            const headers = tables[i].header;
            let headerRow = '<tr class="bg-[var(--accent)]">';
            for (let j = 0; j < headers.length; j++) {
              headerRow += '<th class="border border-[var(--border)] px-4 py-2 text-left text-sm font-semibold text-[var(--text)]">' + headers[j] + '</th>';
            }
            headerRow += '</tr>';
            
            result.getTableRows(i, 0, tables[i].rows,
              function(html, code, rows) {
                if (code) {
                  msgLogs('<span class="text-red-500">Error: ' + wialon.core.Errors.getErrorText(code) + '</span>');
                  return;
                }
                let tableHtml = html + headerRow;
                for (let j in rows) {
                  if (typeof rows[j].c == "undefined") continue;
                  const rowClass = (j % 2 == 1) ? 'bg-[var(--accent)]' : '';
                  tableHtml += '<tr class="' + rowClass + '">';
                  for (let k = 0; k < rows[j].c.length; k++) {
                    const cellValue = getWialonTableValue(rows[j].c[k]);
                    tableHtml += '<td class="border border-[var(--border)] px-4 py-2 text-sm text-[var(--text)]">' + cellValue + '</td>';
                  }
                  tableHtml += '</tr>';
                }
                tableHtml += '</table></div></div>';
                msgLogs(tableHtml);
              }.bind(this, html)
            );
          }
        }

        function getWialonTableValue(data) {
          if (typeof data == "object") {
            if (typeof data.t == "string") return data.t;
            return "";
          }
          return data;
        }

        function clearWialonReportResult() {
          const resSelect = document.getElementById('wialon-res');
          if (!resSelect || !resSelect.value) {
            msgLogs('<span class="text-yellow-500">Seleccione un recurso</span>');
            return;
          }
          
          const sess = wialon.core.Session.getInstance();
          const res = sess.getItem(resSelect.value);
          res.cleanupResult(function(code, data) {
            if (code) {
              msgLogs('<span class="text-red-500">Error: ' + wialon.core.Errors.getErrorText(code) + '</span>');
              return;
            }
            if (!data) {
              msgLogs('<span class="text-green-500"><b>Resultado del reporte limpiado</b></span>');
            }
          });
        }

        // Inicialización básica - el login se hará cuando se muestre la sección de logs
        // (similar a test.js pero el login se hace on-demand)

        // Mostrar por defecto los activos al cargar (solo si no estamos en detalle)
        <?php if ($tab !== 'detalle'): ?>
        window.showViajesActivos();
        <?php endif; ?>

        // Si se redirige después de crear un viaje, mostrar overlay de éxito
        (function(){
          const params = new URLSearchParams(window.location.search);
          if (params.get('created') === '1'){
            const overlay = document.getElementById('loading-overlay');
            const title = document.getElementById('loading-title');
            const sub = document.getElementById('loading-sub');
            const icon = document.getElementById('loading-icon');
            if (overlay && title){
              overlay.classList.remove('hidden');
              title.textContent = 'Viaje creado correctamente';
              if (sub) sub.textContent = 'Redirigiendo al detalle...';
              if (icon) icon.style.display = '';
              // Ocultar spinner y mostrar ícono de éxito
              const spinner = overlay.querySelector('svg');
              if (spinner) spinner.style.display = 'none';
              setTimeout(function(){
                overlay.classList.add('hidden');
                // Limpiar la URL removiendo created=1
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
              title.textContent = 'Viaje actualizado correctamente';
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
                if (spinner) spinner.style.display = '';
              }, 1800);
            }
          }
          if (params.get('deleted') === '1'){
            try { new Notyf({ duration: 2000, ripple: false, position: { x:'right', y:'bottom' } }).success('Viaje eliminado'); } catch(_){ }
            const clean = new URL(window.location.href);
            clean.searchParams.delete('deleted');
            window.history.replaceState({}, '', clean.toString());
          }
        })();

        // Funcionalidad del menú de acciones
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
        }

        // Funcionalidad de eliminación de viajes
        let viajeToDelete = null;
        
        // Función para mostrar modal de confirmación
        window.confirmDeleteViaje = function(viajeId, vehiculo) {
          viajeToDelete = viajeId;
          const modal = document.getElementById('modal-delete-viaje');
          const vehiculoElement = document.getElementById('delete-viaje-vehiculo');
          
          if (modal && vehiculoElement) {
            vehiculoElement.textContent = vehiculo;
            modal.classList.remove('hidden');
          }
        };
        
        // Manejar botones del modal de eliminación
        const deleteModal = document.getElementById('modal-delete-viaje');
        const deleteCancel = document.getElementById('delete-viaje-cancel');
        const deleteConfirm = document.getElementById('delete-viaje-confirm');
        
        function closeDeleteModal() {
          if (deleteModal) {
            deleteModal.classList.add('hidden');
            viajeToDelete = null;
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
            if (viajeToDelete) {
              // Mostrar overlay mientras se elimina
              const overlay = document.getElementById('loading-overlay');
              const title = document.getElementById('loading-title');
              const sub = document.getElementById('loading-sub');
              const icon = document.getElementById('loading-icon');
              if (overlay && title){
                overlay.classList.remove('hidden');
                title.textContent = 'Eliminando viaje...';
                if (sub) sub.textContent = 'Por favor espera';
                if (icon) icon.style.display = 'none';
                const spinner = overlay.querySelector('svg'); if (spinner) spinner.style.display = '';
              }

              // Enviar por AJAX para poder mostrar feedback
              const fd = new FormData();
              fd.append('__action', 'delete_viaje');
              fd.append('id', String(viajeToDelete));
              fd.append('__ajax', '1');
              fetch('viajes.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' }})
                .then(r => r.json()).then(j => {
                  if (j && j.ok) {
                    if (overlay && title){
                      title.textContent = 'Viaje eliminado correctamente';
                      if (sub) sub.textContent = 'Actualizando lista...';
                      if (icon) icon.style.display = '';
                      const spinner = overlay.querySelector('svg'); if (spinner) spinner.style.display = 'none';
                    }
                    setTimeout(function(){ window.location.href = 'viajes.php?deleted=1'; }, 900);
                  } else {
                    if (overlay) overlay.classList.add('hidden');
                    try { new Notyf({ duration: 2200, ripple: false, position: { x:'right', y:'bottom' }}).error('No se pudo eliminar'); } catch(_){ }
                  }
                }).catch(()=>{
                  if (overlay) overlay.classList.add('hidden');
                  try { new Notyf({ duration: 2200, ripple: false, position: { x:'right', y:'bottom' }}).error('Error de conexión'); } catch(_){ }
                });
            }
          });
        }
      })();
    </script>
  </body>
</html>