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
// Flash message desde sesión (para PRG)
if (!empty($_SESSION['flash_msg'])) {
  $msg = (string)$_SESSION['flash_msg'];
  unset($_SESSION['flash_msg']);
}

// Acciones: crear / actualizar material (tabla materiales)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string)($_POST['__action'] ?? '');
  if ($action === 'create_material') {
    $nombre = trim((string)($_POST['nombre'] ?? ''));
    $unidad = (string)($_POST['unidad'] ?? 'unidad');
    $stockInit = isset($_POST['stock']) ? (int)$_POST['stock'] : 0;
    if ($nombre !== '') {
      try {
        $db->beginTransaction();
        $st = $db->prepare('INSERT INTO materiales (nombre, unidad, activo, creado_en) VALUES (:n, :u, 1, NOW())');
        $st->execute([':n'=>$nombre, ':u'=>in_array($unidad, ['unidad','metros','kg','litros'], true) ? $unidad : 'unidad']);
        $newId = (int)$db->lastInsertId();
        // Crear stock inicial (entero)
        $db->prepare('INSERT INTO inventario (material_id, stock) VALUES (:m, :s)')
           ->execute([':m'=>$newId, ':s'=>$stockInit]);
        $db->commit();
        $msg = 'Material creado.';
      } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        $msg = 'No se pudo crear el material (verifica duplicados).';
      }
    } else { $msg = 'El nombre es obligatorio.'; }
  } elseif ($action === 'update_material') {
    $id = (int)($_POST['id'] ?? 0);
    $nombre = trim((string)($_POST['nombre'] ?? ''));
    $unidad = (string)($_POST['unidad'] ?? 'unidad');
    $activo = isset($_POST['activo']) ? (int)($_POST['activo'] ? 1 : 0) : 1;
    $stockNew = isset($_POST['stock']) ? (int)$_POST['stock'] : null;
    if ($id > 0 && $nombre !== '') {
      try {
        $db->beginTransaction();
        $st = $db->prepare('UPDATE materiales SET nombre = :n, unidad = :u, activo = :a WHERE id = :id');
        $st->execute([':n'=>$nombre, ':u'=>in_array($unidad, ['unidad','metros','kg','litros'], true) ? $unidad : 'unidad', ':a'=>$activo, ':id'=>$id]);
        if ($stockNew !== null) {
          // Asegurar fila y actualizar stock como entero
          $db->prepare('INSERT IGNORE INTO inventario (material_id, stock) VALUES (:m, 0)')->execute([':m'=>$id]);
          $db->prepare('UPDATE inventario SET stock = :s WHERE material_id = :m')->execute([':s'=>$stockNew, ':m'=>$id]);
        }
        $db->commit();
        $msg = 'Material actualizado.'; 
      } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        $msg = 'No se pudo actualizar el material.';
      }
    } else { $msg = 'Datos inválidos para actualizar.'; }
  } elseif ($action === 'delete_material') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
      try {
        $db->beginTransaction();
        // Soft delete: marcar inactivo y opcionalmente poner stock en 0
        $db->prepare('UPDATE materiales SET activo = 0 WHERE id = :id')->execute([':id'=>$id]);
        $db->prepare('INSERT IGNORE INTO inventario (material_id, stock) VALUES (:m, 0)')->execute([':m'=>$id]);
        $db->prepare('UPDATE inventario SET stock = stock WHERE material_id = :m')->execute([':m'=>$id]);
        $db->commit();
        $msg = 'Material eliminado.';
      } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        $msg = 'No se pudo eliminar el material.';
      }
    } else { $msg = 'ID inválido para eliminar.'; }
  }
  // POST-Redirect-GET para evitar reenvío de formularios en refresh
  try {
    if (!headers_sent()) {
      $_SESSION['flash_msg'] = $msg !== '' ? $msg : 'Acción procesada.';
      header('Location: inventario.php');
      exit;
    }
  } catch (Throwable $e) { /* si no se puede redirigir, continuar */ }
}

// Datos
$qTerm = trim((string)($_GET['q'] ?? ''));
$params = [];
$where = '';
if ($qTerm !== '') {
  $where = 'WHERE nombre LIKE :q';
  $params[':q'] = "%$qTerm%";
}

$rows = [];
try {
  // Siempre listar solo activos; si hay término de búsqueda, agregarlo
  $sql = 'SELECT m.id, m.nombre, m.unidad, m.activo, COALESCE(i.stock, 0) AS stock
          FROM materiales m
          LEFT JOIN inventario i ON i.material_id = m.id
          WHERE m.activo = 1';
  if ($qTerm !== '') { $sql .= ' AND m.nombre LIKE :q'; }
  $sql .= ' ORDER BY m.nombre ASC';
  $st = $db->prepare($sql);
  $st->execute($params);    
  $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $rows = []; }

// Filtros de movimientos
$mvTipo = isset($_GET['tipo']) && in_array($_GET['tipo'], ['in','out'], true) ? (string)$_GET['tipo'] : '';
$mvMat  = isset($_GET['material_id']) ? (int)$_GET['material_id'] : 0;
$mvDesde = trim((string)($_GET['desde'] ?? ''));
$mvHasta = trim((string)($_GET['hasta'] ?? ''));

$mvRows = [];
try {
  $mvWhere = [];
  $mvParams = [];
  if ($mvTipo !== '') { $mvWhere[] = 'im.tipo = :t'; $mvParams[':t'] = $mvTipo; }
  if ($mvMat > 0) { $mvWhere[] = 'im.material_id = :m'; $mvParams[':m'] = $mvMat; }
  if ($mvDesde !== '') { $mvWhere[] = 'im.creado_en >= :d'; $mvParams[':d'] = $mvDesde . ' 00:00:00'; }
  if ($mvHasta !== '') { $mvWhere[] = 'im.creado_en <= :h'; $mvParams[':h'] = $mvHasta . ' 23:59:59'; }
  $mvSql = 'SELECT im.id, im.material_id, im.cantidad, im.tipo, im.referencia, im.creado_en, m.nombre, m.unidad
            FROM inventario_movimientos im
            LEFT JOIN materiales m ON m.id = im.material_id';
  if (!empty($mvWhere)) { $mvSql .= ' WHERE ' . implode(' AND ', $mvWhere); }
  $mvSql .= ' ORDER BY im.creado_en DESC, im.id DESC LIMIT 200';
  $st = $db->prepare($mvSql);
  $st->execute($mvParams);
  $mvRows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $mvRows = []; }
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Inventario</title>
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
      .confirm-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.4); backdrop-filter: blur(5px); z-index: 10000; }
      
      /* Botón principal - Nuevo material */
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
      <div class="deep-ui-card p-6 mb-6">
        <div class="flex items-start md:items-center justify-between gap-3 flex-wrap">
          <div class="flex-1 min-w-0">
            <div class="flex items-center gap-3">
              <h1 class="text-2xl font-bold mb-1">Inventario de materiales</h1>
            </div>
            <div class="flex items-center gap-3">
              <p class="text-[var(--text-muted)] flex-1">Administra el stock; registra entradas y salidas.</p>
            </div>
          </div>
          <div class="w-full md:w-auto md:ml-auto flex items-center gap-2 mt-3 md:mt-0">
            <button id="open-create-material" type="button" class="btn-primary-action flex items-center gap-2">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
              Nuevo material
            </button>
          </div>
        </div>
      </div>

      <?php if ($msg): ?>
        <div class="mb-4 p-3 rounded border border-[var(--border)] bg-[var(--card)]"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
        <script>(function(){ try { new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }}).success('<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>'); } catch(_) {} })();</script>
      <?php endif; ?>

      <section class="deep-ui-card p-0 overflow-hidden">
        <div class="px-4 py-3 md:p-6 border-b border-[var(--border)] flex flex-col md:flex-row md:items-center md:justify-between gap-2">
          <h2 class="text-lg md:text-xl font-semibold">Materiales</h2>
          <div class="md:ml-auto flex items-center gap-2 w-full md:w-auto">
            <button type="button" id="toggle-filtros" class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Filtrar</button>
          </div>
        </div>
        <div class="px-4 md:px-6 pb-4">
          <form id="filtros-form" method="get" class="deep-ui-card p-3 grid grid-cols-1 md:grid-cols-[1fr_auto] gap-2 mt-2 hidden">
            <input type="text" name="q" value="<?= htmlspecialchars($qTerm, ENT_QUOTES, 'UTF-8') ?>" placeholder="Buscar material" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full" />
            <div class="flex gap-2">
              <button class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Aplicar</button>
              <a href="inventario.php" class="deep-ui-button px-4 py-2 rounded-xl w-full md:w-auto">Limpiar</a>
            </div>
          </form>
        </div>

        <div class="p-4 overflow-x-auto">
          <table class="hidden md:table min-w-full text-sm">
            <thead class="text-left text-[var(--text-muted)]">
              <tr>
                <th class="py-2 pr-3">Material</th>
                <th class="py-2 pr-3">Stock</th>
                <th class="py-2 pr-3 text-right">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $r): ?>
              <tr class="border-t border-[var(--border)]">
                <td class="py-2 pr-3 truncate max-w-[500px]"><?= htmlspecialchars((string)$r['nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                <td class="py-2 pr-3 font-medium"><?= number_format((int)($r['stock'] ?? 0), 0, ',', '.') ?></td>
                <td class="py-2 pr-3 text-right">
                  <div class="inline-flex gap-2">
                    <button type="button" class="deep-ui-button px-3 py-1.5 rounded-lg" onclick="toggleEdit(<?= (int)$r['id'] ?>)">Editar</button>
                    <form method="post" class="inline delete-material-form">
                      <input type="hidden" name="__action" value="delete_material" />
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>" />
                      <button class="deep-ui-button px-3 py-1.5 rounded-lg">Eliminar</button>
                    </form>
                  </div>
                </td>
              </tr>
              <tr id="edit-row-<?= (int)$r['id'] ?>" class="border-t border-[var(--border)]" style="display:none;">
                <td colspan="2" class="py-3">
                  <form method="post" class="grid grid-cols-1 md:grid-cols-[1fr_auto_auto_auto_auto] gap-2 items-end">
                    <input type="hidden" name="__action" value="update_material" />
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>" />
                    <div>
                      <label class="block text-sm mb-1">Nombre</label>
                      <input name="nombre" value="<?= htmlspecialchars((string)$r['nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
                    </div>
                    <div>
                      <label class="block text-sm mb-1">Stock</label>
                      <input type="number" step="1" name="stock" value="<?= (int)($r['stock'] ?? 0) ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                    </div>
                    <div>
                      <label class="block text-sm mb-1">Unidad</label>
                      <select name="unidad" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                        <?php $u = (string)$r['unidad']; ?>
                        <option value="unidad" <?= $u==='unidad'?'selected':'' ?>>Unidad</option>
                        <option value="metros" <?= $u==='metros'?'selected':'' ?>>Metros</option>
                        <option value="kg" <?= $u==='kg'?'selected':'' ?>>Kilogramos</option>
                        <option value="litros" <?= $u==='litros'?'selected':'' ?>>Litros</option>
                      </select>
                    </div>
                    <div>
                      <label class="block text-sm mb-1">Activo</label>
                      <select name="activo" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                        <option value="1" <?= ((int)$r['activo']===1)?'selected':'' ?>>Sí</option>
                        <option value="0" <?= ((int)$r['activo']===0)?'selected':'' ?>>No</option>
                      </select>
                    </div>
                    <div class="flex gap-2">
                      <button class="deep-ui-button px-4 py-2 rounded-xl">Guardar</button>
                      <button type="button" class="deep-ui-button px-4 py-2 rounded-xl" onclick="toggleEdit(<?= (int)$r['id'] ?>)">Cancelar</button>
                    </div>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>

          <!-- móvil -->
          <div class="md:hidden grid grid-cols-1 gap-3">
            <?php foreach ($rows as $r): ?>
            <div class="deep-ui-card p-3">
              <div class="flex items-center justify-between gap-2">
                <div class="font-medium truncate max-w-[60%]"><?= htmlspecialchars((string)$r['nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="flex gap-2 shrink-0">
                  <button type="button" class="deep-ui-button px-3 py-2 rounded-lg" onclick="toggleEdit(<?= (int)$r['id'] ?>)">Editar</button>
                  <form method="post" class="inline delete-material-form">
                    <input type="hidden" name="__action" value="delete_material" />
                    <input type="hidden" name="id" value="<?= (int)$r['id'] ?>" />
                    <button class="deep-ui-button px-3 py-2 rounded-lg">Eliminar</button>
                  </form>
                </div>
              </div>
              <div class="text-xs text-[var(--text-muted)] mt-2">Stock: <span class="font-medium"><?= number_format((int)($r['stock'] ?? 0), 0, ',', '.') ?></span></div>
              <div id="edit-card-<?= (int)$r['id'] ?>" class="mt-2" style="display:none;">
                <form method="post" class="grid grid-cols-1 gap-2">
                  <input type="hidden" name="__action" value="update_material" />
                  <input type="hidden" name="id" value="<?= (int)$r['id'] ?>" />
                  <input name="nombre" value="<?= htmlspecialchars((string)$r['nombre'], ENT_QUOTES, 'UTF-8') ?>" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                  <input type="number" step="1" name="stock" value="<?= (int)($r['stock'] ?? 0) ?>" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" placeholder="Stock" />
                  <select name="unidad" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <?php $u = (string)$r['unidad']; ?>
                    <option value="unidad" <?= $u==='unidad'?'selected':'' ?>>Unidad</option>
                    <option value="metros" <?= $u==='metros'?'selected':'' ?>>Metros</option>
                    <option value="kg" <?= $u==='kg'?'selected':'' ?>>Kilogramos</option>
                    <option value="litros" <?= $u==='litros'?'selected':'' ?>>Litros</option>
                  </select>
                  <select name="activo" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <option value="1" <?= ((int)$r['activo']===1)?'selected':'' ?>>Activo</option>
                    <option value="0" <?= ((int)$r['activo']===0)?'selected':'' ?>>Inactivo</option>
                  </select>
                  <div class="flex gap-2">
                    <button class="deep-ui-button px-4 py-2 rounded-xl">Guardar</button>
                    <button type="button" class="deep-ui-button px-4 py-2 rounded-xl" onclick="toggleEdit(<?= (int)$r['id'] ?>)">Cancelar</button>
                  </div>
                </form>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

    </main>
  </body>
</html>

<div id="modal-create-material" class="hidden" role="dialog" aria-modal="true" aria-labelledby="modal-material-title">
  <div class="confirm-overlay" style="backdrop-filter: blur(4px); background: rgba(0,0,0,0.4);"></div>
  <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
    <div id="modal-material-card" class="deep-ui-card w-full max-w-md p-5 relative shadow-xl transition-all duration-200" style="opacity:0; transform: translateY(8px);">
      <button id="create-material-close" class="absolute top-3 right-3 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
      <div class="mb-3">
        <h3 id="modal-material-title" class="text-lg font-semibold">Nuevo material</h3>
        <p class="text-sm text-[var(--text-muted)]">Registra un material con su stock inicial y unidad.</p>
      </div>
      <form id="create-material-form" method="post" class="grid grid-cols-1 gap-3">
        <input type="hidden" name="__action" value="create_material" />
        <div>
          <label class="block text-sm mb-1" for="nuevo-material-nombre">Nombre</label>
          <input id="nuevo-material-nombre" name="nombre" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required autocomplete="off" />
          <div class="text-[10px] text-[var(--text-muted)] mt-1">Ej.: Cable UTP, Abrazadera, Terminal DC...</div>
        </div>
        <div class="grid grid-cols-2 gap-2">
          <div>
            <label class="block text-sm mb-1" for="nuevo-material-stock">Stock inicial</label>
            <input id="nuevo-material-stock" type="number" step="1" min="0" name="stock" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" placeholder="0" />
          </div>
          <div>
            <label class="block text-sm mb-1" for="nuevo-material-unidad">Unidad</label>
            <select id="nuevo-material-unidad" name="unidad" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
              <option value="unidad">Unidad</option>
              <option value="metros">Metros</option>
              <option value="kg">Kilogramos</option>
              <option value="litros">Litros</option>
            </select>
          </div>
        </div>
        <div class="flex justify-end gap-2 pt-1">
          <button type="button" id="create-material-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
          <button class="deep-ui-button px-4 py-2 rounded-xl bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)]" type="submit">Crear</button>
        </div>
      </form>
    </div>
  </div>
  
</div>

<script>
  (function(){
    function toggleEdit(id){
      const row = document.getElementById('edit-row-' + id);
      const card = document.getElementById('edit-card-' + id);
      if (row) { row.style.display = (row.style.display === 'none' || row.style.display === '') ? 'table-row' : 'none'; }
      if (card) { card.style.display = (card.style.display === 'none' || card.style.display === '') ? 'block' : 'none'; }
    }
    window.toggleEdit = toggleEdit;

    const modal = document.getElementById('modal-create-material');
    const openBtn = document.getElementById('open-create-material');
    const closeBtn = document.getElementById('create-material-close');
    const cancelBtn = document.getElementById('create-material-cancel');
    const form = document.getElementById('create-material-form');
    function openModal(){ 
      if (!modal) return; 
      modal.classList.remove('hidden'); 
      // animación
      const card = document.getElementById('modal-material-card');
      if (card){ card.style.opacity = '1'; card.style.transform = 'translateY(0)'; }
      // foco inicial
      setTimeout(function(){ const first = document.getElementById('nuevo-material-nombre'); if (first) first.focus(); }, 50);
      // trap de foco mínimo
      const focusables = modal.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
      if (focusables.length){
        const firstEl = focusables[0];
        const lastEl = focusables[focusables.length - 1];
        function handleTrap(e){
          if (e.key !== 'Tab') return;
          if (e.shiftKey && document.activeElement === firstEl){ e.preventDefault(); lastEl.focus(); }
          else if (!e.shiftKey && document.activeElement === lastEl){ e.preventDefault(); firstEl.focus(); }
        }
        modal.__trap = handleTrap;
        document.addEventListener('keydown', handleTrap);
      }
    }
    function closeModal(){ 
      if (!modal) return; 
      const card = document.getElementById('modal-material-card');
      if (card){ card.style.opacity = '0'; card.style.transform = 'translateY(8px)'; }
      setTimeout(function(){ modal.classList.add('hidden'); }, 120);
      if (modal.__trap) { document.removeEventListener('keydown', modal.__trap); modal.__trap = null; }
    }
    if (openBtn) openBtn.addEventListener('click', openModal);
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    if (modal) modal.addEventListener('click', function(e){ if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && !modal.classList.contains('hidden')) closeModal(); });
    if (form) form.addEventListener('submit', function(){ setTimeout(closeModal, 0); });

    // Toggle filtros
    const toggleBtn = document.getElementById('toggle-filtros');
    const filtrosForm = document.getElementById('filtros-form');
    if (toggleBtn && filtrosForm) {
      toggleBtn.addEventListener('click', function(){ filtrosForm.classList.toggle('hidden'); });
    }

    // Confirmación Notyf con botones Confirmar / Cancelar para eliminar material
    try {
      const notyf = new Notyf({ duration: 0, ripple: false, position: { x: 'right', y: 'bottom' }});
      let activeConfirm = null;
      const forms = document.querySelectorAll('form.delete-material-form');
      forms.forEach(function(f){
        f.addEventListener('submit', function(ev){
          // Interceptar y mostrar confirmación
          if (!f.__confirming) {
            ev.preventDefault();
            // Cerrar confirm previo si existe
            if (activeConfirm) { try { notyf.dismiss(activeConfirm); } catch(_) {} activeConfirm = null; }
            const html = '<div class="flex items-center gap-2">' +
                         '<span>Confirmar eliminación</span>' +
                         '<button type="button" class="deep-ui-button px-2 py-1 rounded-lg" data-role="confirm">Confirmar</button>' +
                         '<button type="button" class="deep-ui-button px-2 py-1 rounded-lg" data-role="cancel">Cancelar</button>' +
                         '</div>';
            const notif = notyf.open({ type: 'warning', message: html, duration: 0 });
            activeConfirm = notif;
            // Adjuntar manejadores a los botones
            setTimeout(function(){
              const container = notif?.target || document.body;
              const confirmBtn = container.querySelector('[data-role="confirm"]');
              const cancelBtn = container.querySelector('[data-role="cancel"]');
              if (confirmBtn) confirmBtn.addEventListener('click', function(){
                try { notyf.dismiss(notif); } catch(_) {}
                activeConfirm = null;
                f.__confirming = true;
                f.submit();
              });
              if (cancelBtn) cancelBtn.addEventListener('click', function(){
                try { notyf.dismiss(notif); } catch(_) {}
                activeConfirm = null;
              });
            }, 0);
          }
        });
      });
    } catch(_) {}
  })();
</script>

