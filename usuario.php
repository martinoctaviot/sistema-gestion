<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

require_once __DIR__ . '/config/database.php';

$isAdmin = (string)($_SESSION['user_rol'] ?? '') === 'admin';
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) { header('Location: configuracion.php?tab=usuarios'); exit; }

$msg = '';

// Permisos de edición: admin o dueño del perfil
$canEdit = $isAdmin || ($id === (int)($_SESSION['user_id'] ?? 0));

// Actualización rápida si tiene permisos (admin o dueño)
if ($canEdit && $_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if ($isAdmin && isset($_POST['action']) && $_POST['action'] === 'delete' && $id !== (int)$_SESSION['user_id']) {
      $db->prepare('DELETE FROM usuarios WHERE id=:id')->execute([':id'=>$id]);
      header('Location: configuracion.php?tab=usuarios&notice=usuario_eliminado'); exit;
    }
    $sql = 'UPDATE usuarios SET nombre=:n, email=:e, telefono=:t, rol=:r, actualizado_en=NOW() WHERE id=:id';
    $db->prepare($sql)->execute([
      ':n'=>trim($_POST['nombre'] ?? ''),
      ':e'=>trim($_POST['email'] ?? ''),
      ':t'=>trim($_POST['telefono'] ?? ''),
      ':r'=>trim($_POST['rol'] ?? ''),
      ':id'=>$id,
    ]);
    $msg = 'Usuario actualizado.';
  } catch (Throwable $e) { $msg = 'No se pudo actualizar.'; }
}

// Cargar datos
try {
  $db = $db ?? (new Database())->getConnection();
  $q = $db->prepare('SELECT id, empresa_id, nombre, email, telefono, avatar, rol, creado_en, actualizado_en, ultimo_acceso FROM usuarios WHERE id=:id LIMIT 1');
  $q->execute([':id'=>$id]);
  $user = $q->fetch(PDO::FETCH_ASSOC);
  if (!$user) { header('Location: configuracion.php?tab=usuarios'); exit; }
  // Obtener nombre de empresa si existe
  $empresaNombre = '';
  if (!empty($user['empresa_id'])) {
    try {
      $qe = $db->prepare('SELECT nombre FROM empresas WHERE id=:id LIMIT 1');
      $qe->execute([':id'=>(int)$user['empresa_id']]);
      $empresaNombre = (string)($qe->fetchColumn() ?: '');
    } catch (Throwable $e) {}
  }
  // Iniciales para fallback de avatar
  $parts = preg_split('/\s+/', trim((string)$user['nombre']));
  $f = $parts[0] ?? '';
  $l = $parts[count($parts)-1] ?? '';
  $userInitials = mb_strtoupper(mb_substr($f,0,1) . ($l!==$f ? mb_substr($l,0,1) : ''));
} catch (Throwable $e) { header('Location: configuracion.php?tab=usuarios'); exit; }
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Usuario</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
      .confirm-overlay { position: fixed; inset: 0; background: rgba(8,12,22,0.6); backdrop-filter: blur(4px); z-index: 9999; }
      .notyf { z-index: 10000 !important; }
      .notyf__icon { display: none !important; }
      .notyf__toast { border-radius: 12px; padding: 10px 14px; }
      @media (max-width: 480px) {
        .notyf__toast { width: calc(100% - 24px) !important; margin: 0 12px 12px !important; left: 12px !important; right: 12px !important; }
        .notyf__wrapper{ margin-bottom: 64px !important; }
        .notyf__message { font-size: 0.9rem; }
      }
      @media (max-width:480px){ .logout-actions{ flex-direction: column; } .logout-actions button{ width:100%; } }
      /* Botón volver más compacto en móvil */
      @media (max-width:480px){ #back-list-btn { padding-top: 8px; padding-bottom: 8px; } }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <main class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
      <div class="mb-3">
        <a id="back-list-btn" href="configuracion.php?tab=usuarios" class="deep-ui-button px-4 py-2 rounded-xl inline-flex items-center gap-2 w-full md:w-auto justify-center ring-1 ring-[var(--border)] hover:ring-[var(--primary)]">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/><line x1="9" y1="12" x2="21" y2="12"/></svg>
          Volver al listado
        </a>
      </div>
      <div class="deep-ui-card p-6 mb-6">
        <div class="flex items-center gap-3">
          <?php if (!empty($user['avatar'])): ?>
            <img src="<?= htmlspecialchars($user['avatar'], ENT_QUOTES, 'UTF-8') ?>" class="h-12 w-12 rounded-full object-cover" alt="Avatar" />
          <?php else: ?>
            <div class="h-12 w-12 rounded-full bg-[var(--accent)] flex items-center justify-center text-[var(--text-muted)] text-sm font-medium"><?= htmlspecialchars($userInitials, ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
          <div>
            <h1 class="text-2xl font-bold mb-1"><?= htmlspecialchars($user['nombre'], ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="text-[var(--text-muted)] text-sm">Correo: <?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></p>
          </div>
        </div>
      </div>

      <?php if ($msg): ?>
        <div class="mb-4 p-3 rounded border border-[var(--border)] bg-[var(--card)]"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <section class="deep-ui-card p-6 lg:col-span-2">
          <h2 class="text-xl font-semibold mb-2">Información del usuario</h2>
          <p class="text-[var(--text-muted)] text-sm mb-4">Resumen con datos clave.</p>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <?php if ($empresaNombre !== ''): ?>
              <div>
                <div class="text-[var(--text-muted)]">Empresa</div>
                <div class="font-medium"><?= htmlspecialchars($empresaNombre, ENT_QUOTES, 'UTF-8') ?></div>
              </div>
            <?php endif; ?>
            <div>
              <div class="text-[var(--text-muted)]">Rol</div>
              <div class="font-medium capitalize"><?= htmlspecialchars((string)$user['rol'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div>
              <div class="text-[var(--text-muted)]">Teléfono</div>
              <div class="font-medium"><?= htmlspecialchars((string)$user['telefono'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div>
              <div class="text-[var(--text-muted)]">Último acceso</div>
              <div class="font-medium"><?= htmlspecialchars((string)$user['ultimo_acceso'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div>
              <div class="text-[var(--text-muted)]">Creado</div>
              <div class="font-medium"><?= htmlspecialchars((string)$user['creado_en'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div>
              <div class="text-[var(--text-muted)]">Actualizado</div>
              <div class="font-medium"><?= htmlspecialchars((string)$user['actualizado_en'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
          </div>
        </section>

        <section class="deep-ui-card p-6">
          <h2 class="text-xl font-semibold">Editar usuario</h2>
          <?php if ($canEdit): ?>
            <form method="post" class="space-y-3">
              <div>
                <label class="block text-sm mb-1">Nombre</label>
                <input name="nombre" value="<?= htmlspecialchars($user['nombre'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
              <div>
                <label class="block text-sm mb-1">Email</label>
                <input name="email" value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
              <div>
                <label class="block text-sm mb-1">Teléfono</label>
                <input name="telefono" value="<?= htmlspecialchars((string)$user['telefono'], ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
              <?php if ($isAdmin): ?>
                <div>
                  <label class="block text-sm mb-1">Rol</label>
                  <select name="rol" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                    <?php
                      $rolesBase = ['admin','tecnico'];
                      $roles = $user['rol'] === 'tecnico' ? ['tecnico','admin'] : $rolesBase;
                      foreach($roles as $r):
                    ?>
                      <option value="<?= $r ?>" <?= $user['rol']===$r?'selected':'' ?>><?= ucfirst($r) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              <?php endif; ?>
              <div class="flex gap-2">
                <button class="deep-ui-button px-4 py-2 rounded-xl">Guardar</button>
                <?php if ($isAdmin && $id !== (int)$_SESSION['user_id']): ?>
                  <button id="delete-user-btn" type="button" class="deep-ui-button px-4 py-2 rounded-xl">Eliminar</button>
                <?php endif; ?>
              </div>
            </form>
          <?php else: ?>
            <p class="text-sm text-[var(--text-muted)]">No tienes permisos de edición.</p>
          <?php endif; ?>
        </section>
      </div>
    </main>
    <script>
      (function(){
        const delBtn = document.getElementById('delete-user-btn');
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
              <div class=\"font-medium mb-3\">¿Eliminar este usuario?</div>
              <div class=\"flex justify-center gap-3 logout-actions\">
                <button id=\"confirm-deluser\" class=\"deep-ui-button px-4 py-2 rounded-lg\">Eliminar</button>
                <button id=\"cancel-deluser\" class=\"deep-ui-button px-4 py-2 rounded-lg\">Cancelar</button>
              </div>
            </div>`;
          const notif = notyf.open({ type: 'error', message: html });
          setTimeout(() => {
            const ok = document.getElementById('confirm-deluser');
            const cancel = document.getElementById('cancel-deluser');
            const closeAll = () => { try { notyf.dismiss(notif); } catch(e) {} if (overlay && overlay.parentNode) overlay.remove(); };
            if (ok) ok.addEventListener('click', () => {
              const form = document.createElement('form');
              form.method = 'post';
              form.innerHTML = '<input type="hidden" name="action" value="delete" />';
              document.body.appendChild(form);
              form.submit();
            });
            if (cancel) cancel.addEventListener('click', closeAll);
            overlay.addEventListener('click', closeAll);
          }, 0);
        });
      })();
    </script>
    <?php if (!empty($msg)): ?>
    <script>
      (function(){
        try {
          const notyf = new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }});
          notyf.success('<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>');
        } catch(_) {}
      })();
    </script>
    <?php endif; ?>
  </body>
</html>


