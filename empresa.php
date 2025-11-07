<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/config/database.php';

$isAdmin = (string)($_SESSION['user_rol'] ?? '') === 'admin';
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { header('Location: configuracion.php?tab=empresas'); exit; }

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
  try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (isset($_POST['action']) && $_POST['action'] === 'delete') {
      $db->prepare('DELETE FROM empresas WHERE id=:id')->execute([':id'=>$id]);
      header('Location: configuracion.php?tab=empresas&notice=empresa_eliminada'); exit;
    }
    $sql = 'UPDATE empresas SET nombre=:n, razon_social=:rs, rut=:rut, giro=:g, direccion=:d, telefono=:t, email_contacto=:e, estado=:es, actualizado_en=NOW() WHERE id=:id';
    $db->prepare($sql)->execute([
      ':n'=>trim($_POST['nombre'] ?? ''),
      ':rs'=>trim($_POST['razon_social'] ?? ''),
      ':rut'=>trim($_POST['rut'] ?? ''),
      ':g'=>trim($_POST['giro'] ?? ''),
      ':d'=>trim($_POST['direccion'] ?? ''),
      ':t'=>trim($_POST['telefono'] ?? ''),
      ':e'=>trim($_POST['email_contacto'] ?? ''),
      ':es'=>trim($_POST['estado'] ?? 'activa'),
      ':id'=>$id,
    ]);
    $msg = 'Empresa actualizada.';
  } catch (Throwable $e) { $msg = 'No se pudo actualizar.'; }
}

try {
  $db = $db ?? (new Database())->getConnection();
  $q = $db->prepare('SELECT * FROM empresas WHERE id=:id LIMIT 1');
  $q->execute([':id'=>$id]);
  $empresa = $q->fetch(PDO::FETCH_ASSOC);
  if (!$empresa) { header('Location: configuracion.php?tab=empresas'); exit; }
} catch (Throwable $e) { header('Location: configuracion.php?tab=empresas'); exit; }
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Empresa</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
      .confirm-overlay { position: fixed; inset: 0; background: rgba(8,12,22,0.6); backdrop-filter: blur(4px); z-index: 9999; }
      .notyf { z-index: 10000 !important; }
      .notyf__icon { display: none !important; }
      .notyf__toast { border-radius: 12px; padding: 10px 14px; }
      @media (max-width: 480px) { .notyf__toast { width: calc(100% - 24px) !important; margin: 0 12px 12px !important; left: 12px !important; right: 12px !important; } .notyf__wrapper{ margin-bottom: 64px !important; } }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <main class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
      <div class="mb-3">
        <a href="configuracion.php?tab=empresas" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 w-full md:w-auto justify-center ring-1 ring-[var(--border)] hover:ring-[var(--primary)]">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/><line x1="9" y1="12" x2="21" y2="12"/></svg>
          Volver al listado
        </a>
      </div>

      <div class="deep-ui-card p-6 mb-6">
        <h1 class="text-2xl font-bold mb-2"><?= htmlspecialchars($empresa['nombre'], ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="text-[var(--text-muted)] text-sm">RUT: <?= htmlspecialchars($empresa['rut'], ENT_QUOTES, 'UTF-8') ?></p>
      </div>

      <?php if ($msg): ?>
        <script>
          (function(){
            try { new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }}).success('<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>'); } catch(_) {}
          })();
        </script>
      <?php endif; ?>

      <section class="deep-ui-card p-6">
        <h2 class="text-xl font-semibold">Editar empresa</h2>
        <?php if ($isAdmin): ?>
          <form method="post" class="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-4">
            <div class="sm:col-span-2">
              <label class="block text-sm mb-1">Nombre</label>
              <input name="nombre" value="<?= htmlspecialchars($empresa['nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div class="sm:col-span-2">
              <label class="block text-sm mb-1">Razón social</label>
              <input name="razon_social" value="<?= htmlspecialchars((string)$empresa['razon_social'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div>
              <label class="block text-sm mb-1">RUT</label>
              <input name="rut" value="<?= htmlspecialchars($empresa['rut'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div>
              <label class="block text-sm mb-1">Giro</label>
              <input name="giro" value="<?= htmlspecialchars((string)$empresa['giro'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div class="sm:col-span-2">
              <label class="block text-sm mb-1">Dirección</label>
              <input name="direccion" value="<?= htmlspecialchars((string)$empresa['direccion'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div>
              <label class="block text-sm mb-1">Teléfono</label>
              <input name="telefono" value="<?= htmlspecialchars((string)$empresa['telefono'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div>
              <label class="block text-sm mb-1">Email de contacto</label>
              <input type="email" name="email_contacto" value="<?= htmlspecialchars($empresa['email_contacto'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
            </div>
            <div class="sm:col-span-2">
              <label class="block text-sm mb-1">Estado</label>
              <select name="estado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                <?php $estados=['activa','inactiva']; foreach($estados as $es): ?>
                  <option value="<?= $es ?>" <?= $empresa['estado']===$es?'selected':'' ?>><?= ucfirst($es) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="sm:col-span-2 flex gap-2 mt-2">
              <button class="deep-ui-button px-4 py-2 rounded-xl">Guardar</button>
              <button type="button" id="delete-company-btn" class="deep-ui-button px-4 py-2 rounded-xl">Eliminar</button>
            </div>
          </form>
        <?php else: ?>
          <p class="text-sm text-[var(--text-muted)]">Sin permisos de edición.</p>
        <?php endif; ?>
      </section>
    </main>
    <script>
      (function(){
        const delBtn = document.getElementById('delete-company-btn');
        if (!delBtn) return;
        delBtn.addEventListener('click', function(){
          const overlay = document.createElement('div');
          overlay.className = 'confirm-overlay';
          document.body.appendChild(overlay);
          const notyf = new Notyf({ duration: 0, ripple: false, dismissible: false, position: { x: 'center', y: 'center' } });
          const html = `
            <div class="text-sm text-center">
              <div class="flex items-center justify-center mb-3">
                <svg xmlns=\"http://www.w3.org/2000/svg\" class=\"h-6 w-6 text-[#e11d48]\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><circle cx=\"12\" cy=\"12\" r=\"10\"/><line x1=\"15\" y1=\"9\" x2=\"9\" y2=\"15\"/><line x1=\"9\" y1=\"9\" x2=\"15\" y2=\"15\"/></svg>
              </div>
              <div class=\"font-medium mb-3\">¿Eliminar esta empresa?</div>
              <div class=\"flex justify-center gap-3 logout-actions\">
                <button id=\"confirm-delcompany\" class=\"deep-ui-button px-4 py-2 rounded-lg\">Eliminar</button>
                <button id=\"cancel-delcompany\" class=\"deep-ui-button px-4 py-2 rounded-lg\">Cancelar</button>
              </div>
            </div>`;
          const notif = notyf.open({ type: 'error', message: html });
          setTimeout(() => {
            const ok = document.getElementById('confirm-delcompany');
            const cancel = document.getElementById('cancel-delcompany');
            const closeAll = () => { try { notyf.dismiss(notif); } catch(e) {} if (overlay && overlay.parentNode) overlay.remove(); };
            if (ok) ok.addEventListener('click', () => {
              const form = document.createElement('form'); form.method='post'; form.innerHTML='<input type="hidden" name="action" value="delete" />'; document.body.appendChild(form); form.submit();
            });
            if (cancel) cancel.addEventListener('click', closeAll);
            overlay.addEventListener('click', closeAll);
          }, 0);
        });
      })();
    </script>
  </body>
</html>


