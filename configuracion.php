<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

require_once __DIR__ . '/config/database.php';

$msg = '';
$notice = (string)($_GET['notice'] ?? '');
if ($notice === 'usuario_eliminado') {
  $msg = 'Usuario eliminado.';
}
$section = isset($_GET['tab']) ? (string)$_GET['tab'] : 'perfil';
$isAdmin = (string)($_SESSION['user_rol'] ?? '') === 'admin';

// Manejo del perfil dentro de Configuración
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__section'] ?? '') === 'perfil') {
  $nombre = trim($_POST['nombre'] ?? '');
  $telefono = trim($_POST['telefono'] ?? '');

  try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // valores actuales
    $qcur = $db->prepare('SELECT nombre, telefono, avatar FROM usuarios WHERE id=:id LIMIT 1');
    $qcur->execute([':id'=>(int)$_SESSION['user_id']]);
    $cur = $qcur->fetch(PDO::FETCH_ASSOC) ?: ['nombre'=>'','telefono'=>'','avatar'=>''];
    $currentName = (string)$cur['nombre'];
    $currentTel  = (string)$cur['telefono'];
    $currentAvatar = (string)$cur['avatar'];

    $avatarPath = $currentAvatar;
    $deleteAvatar = isset($_POST['delete_avatar']) && $_POST['delete_avatar'] === '1';
    if ($deleteAvatar) {
      $avatarPath = '';
      // eliminar archivo físico si pertenece a nuestra carpeta
      if ($currentAvatar !== '' && str_starts_with($currentAvatar, 'assets/avatars/')) {
        $abs = __DIR__ . '/' . $currentAvatar;
        if (is_file($abs)) { @unlink($abs); }
      }
    } else if (!empty($_FILES['avatar']['name']) && is_uploaded_file($_FILES['avatar']['tmp_name'])) {
      $ext = strtolower(pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION));
      $allowed = ['jpg','jpeg','png','webp'];
      if (in_array($ext, $allowed, true)) {
        $dir = __DIR__ . '/assets/avatars';
        if (!is_dir($dir)) { mkdir($dir, 0755, true); }
        $fname = 'u' . (int)$_SESSION['user_id'] . '_' . time() . '.' . $ext;
        $dest = $dir . '/' . $fname;
        if (move_uploaded_file($_FILES['avatar']['tmp_name'], $dest)) {
          $avatarPath = 'assets/avatars/' . $fname;
        }
      }
    }

    $nombreFinal = $nombre !== '' ? $nombre : $currentName;
    $telefonoFinal = $telefono !== '' ? $telefono : $currentTel;
    $hasChanges = ($nombreFinal !== $currentName) || ($telefonoFinal !== $currentTel) || ($avatarPath !== $currentAvatar);
    if ($hasChanges) {
      $sql = 'UPDATE usuarios SET nombre = :n, telefono = :t, avatar = :a, actualizado_en = NOW() WHERE id = :id';
      $db->prepare($sql)->execute([
        ':n' => $nombreFinal,
        ':t' => $telefonoFinal,
        ':a' => $avatarPath,
        ':id'=> (int)$_SESSION['user_id']
      ]);
      $_SESSION['user_nombre'] = $nombreFinal;
      $_SESSION['user_avatar'] = $avatarPath;
      $msg = $deleteAvatar ? 'Avatar eliminado.' : 'Perfil actualizado correctamente.';
    }
    $section = 'perfil';
  } catch (Throwable $e) {
    $msg = 'No se pudo actualizar el perfil.';
    $section = 'perfil';
  }
}

// Cambio de contraseña (Seguridad)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['__section'] ?? '') === 'seguridad') {
  $actual = (string)($_POST['password_actual'] ?? '');
  $nueva  = (string)($_POST['password_nueva'] ?? '');
  $repite = (string)($_POST['password_repite'] ?? '');

  if ($nueva === '' || $repite === '' || $actual === '') {
    $msg = 'Completa todos los campos de contraseña.';
    $section = 'seguridad';
  } elseif ($nueva !== $repite) {
    $msg = 'La nueva contraseña no coincide.';
    $section = 'seguridad';
  } else {
    try {
      $db = (new Database())->getConnection();
      $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
      $q = $db->prepare('SELECT password FROM usuarios WHERE id=:id');
      $q->execute([':id'=>(int)$_SESSION['user_id']]);
      $row = $q->fetch(PDO::FETCH_ASSOC);
      if (!$row || (string)$row['password'] !== $actual) {
        $msg = 'La contraseña actual es incorrecta.';
        $section = 'seguridad';
      } else {
        $db->prepare('UPDATE usuarios SET password=:p, actualizado_en=NOW() WHERE id=:id')
           ->execute([':p'=>$nueva, ':id'=>(int)$_SESSION['user_id']]);
        $msg = 'Contraseña actualizada.';
        $section = 'seguridad';
      }
    } catch (Throwable $e) {
      $msg = 'Error al actualizar la contraseña.';
      $section = 'seguridad';
    }
  }
}

// Datos actuales para el formulario
$nombreActual = (string)($_SESSION['user_nombre'] ?? '');
$emailActual  = (string)($_SESSION['user_email'] ?? '');
$telActual    = '';
try {
  $db = (new Database())->getConnection();
  $q = $db->prepare('SELECT telefono, avatar FROM usuarios WHERE id = :id LIMIT 1');
  $q->execute([':id' => (int)$_SESSION['user_id']]);
  if ($row = $q->fetch(PDO::FETCH_ASSOC)) {
    $telActual = (string)($row['telefono'] ?? '');
    if (!empty($row['avatar'])) { $_SESSION['user_avatar'] = (string)$row['avatar']; }
  }
} catch (Throwable $e) {}

// Usuarios: acciones (solo admin)
if ($section === 'usuarios') {
  try { $db = $db ?? (new Database())->getConnection(); } catch (Throwable $e) {}
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
    $act = (string)($_POST['__section'] ?? '');
    if ($act === 'usuarios_update') {
      $uid = (int)($_POST['id'] ?? 0);
      $nombre = trim($_POST['nombre'] ?? '');
      $email  = trim($_POST['email'] ?? '');
      $telefono = trim($_POST['telefono'] ?? '');
      $rol = trim($_POST['rol'] ?? '');
      $pwd = (string)($_POST['password'] ?? '');
      if ($uid > 0) {
        try {
          $sql = 'UPDATE usuarios SET nombre=:n, email=:e, telefono=:t, rol=:r' . ($pwd !== '' ? ', password=:p' : '') . ', actualizado_en=NOW() WHERE id=:id';
          $params = [':n'=>$nombre, ':e'=>$email, ':t'=>$telefono, ':r'=>$rol, ':id'=>$uid];
          if ($pwd !== '') { $params[':p'] = $pwd; }
          $db->prepare($sql)->execute($params);
          $msg = 'Usuario actualizado.';
        } catch (Throwable $e) { $msg = 'No se pudo actualizar el usuario.'; }
      }
    } elseif ($act === 'usuarios_delete') {
      $uid = (int)($_POST['id'] ?? 0);
      if ($uid > 0 && $uid !== (int)$_SESSION['user_id']) {
        try {
          $db->prepare('DELETE FROM usuarios WHERE id=:id')->execute([':id'=>$uid]);
          $msg = 'Usuario eliminado.';
        } catch (Throwable $e) { $msg = 'No se pudo eliminar el usuario.'; }
      } else {
        $msg = 'No puedes eliminar tu propia cuenta.';
      }
    } elseif ($act === 'usuarios_create') {
      $nombre = trim($_POST['nombre'] ?? '');
      $email  = trim($_POST['email'] ?? '');
      $telefono = trim($_POST['telefono'] ?? '');
      $rol = trim($_POST['rol'] ?? 'tecnico');
      $password = (string)($_POST['password'] ?? '');
      if ($nombre === '' || $email === '' || $password === '') {
        $msg = 'Nombre, email y contraseña son obligatorios.';
      } else {
        try {
          $sql = 'INSERT INTO usuarios (empresa_id, nombre, email, telefono, password, avatar, rol, creado_en) VALUES (NULL, :n, :e, :t, :p, :a, :r, NOW())';
          $db->prepare($sql)->execute([
            ':n'=>$nombre, ':e'=>$email, ':t'=>$telefono, ':p'=>$password, ':a'=>'', ':r'=>$rol
          ]);
          $msg = 'Usuario creado.';
        } catch (Throwable $e) { $msg = 'No se pudo crear el usuario.'; }
      }
    }
  }
}

// Empresas: acciones básicas (crear)
if ($section === 'empresas') {
  try { $db = $db ?? (new Database())->getConnection(); } catch (Throwable $e) {}
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
    $act = (string)($_POST['__section'] ?? '');
    if ($act === 'empresas_create') {
      $nombre = trim($_POST['nombre'] ?? '');
      $razon  = trim($_POST['razon_social'] ?? '');
      $rut    = trim($_POST['rut'] ?? '');
      $giro   = trim($_POST['giro'] ?? '');
      $dir    = trim($_POST['direccion'] ?? '');
      $tel    = trim($_POST['telefono'] ?? '');
      $email  = trim($_POST['email_contacto'] ?? '');
      $estado = trim($_POST['estado'] ?? 'activa');
      if ($nombre === '' || $rut === '' || $email === '') {
        $msg = 'Nombre, RUT y correo de contacto son obligatorios.';
      } else {
        try {
          $sql = 'INSERT INTO empresas (nombre, razon_social, rut, giro, direccion, telefono, email_contacto, estado, fecha_creacion) VALUES (:n,:rs,:rut,:g,:d,:t,:e,:es,NOW())';
          $db->prepare($sql)->execute([
            ':n'=>$nombre, ':rs'=>$razon, ':rut'=>$rut, ':g'=>$giro, ':d'=>$dir, ':t'=>$tel, ':e'=>$email, ':es'=>$estado
          ]);
          $msg = 'Empresa creada.';
        } catch (Throwable $e) { $msg = 'No se pudo crear la empresa.'; }
      }
    }
  }
}
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Configuración</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <style>
      .confirm-overlay { position: fixed; inset: 0; background: rgba(8,12,22,0.6); backdrop-filter: blur(4px); z-index: 9999; }
      .notyf { z-index: 10000 !important; }
      .notyf__icon { display: none !important; }
      @media (max-width:480px){
        .logout-actions{ flex-direction: column; }
        .logout-actions button{ width:100%; }
        /* Elevar notificaciones para que no choquen con el borde inferior */
        .notyf__wrapper{ margin-bottom: 64px !important; }
      }
      /* Modal recorte avatar */
      .crop-modal { position: fixed; inset: 0; z-index: 10050; display: none; }
      .crop-modal.show { display: block; }
      .crop-box { width: 100%; max-width: 420px; }
      .crop-canvas-wrap { width: 100%; aspect-ratio: 1 / 1; position: relative; background: #0f172a; border-radius: 12px; overflow: hidden; }
      .crop-canvas { width: 100%; height: 100%; display: block; }
      .crop-controls { margin-top: 12px; }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <main class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
      <div class="deep-ui-card p-6 mb-6">
        <h1 class="text-2xl font-bold mb-2">Configuración</h1>
        <p class="text-[var(--text-muted)]">Administra tu cuenta y preferencias.</p>
        <div class="mt-4 flex gap-2 flex-wrap">
          <?php
            function tabClass($isActive){
              $base = 'deep-ui-button px-3 py-1.5 rounded-xl whitespace-nowrap';
              if ($isActive) {
                return $base . ' bg-[var(--primary-bg)] text-[var(--primary)] ring-1 ring-[var(--primary)]';
              }
              return $base;
            }
          ?>
          <a href="?tab=perfil" class="<?= tabClass($section==='perfil') ?>">Perfil</a>
          <a href="?tab=seguridad" class="<?= tabClass($section==='seguridad') ?>">Seguridad</a>
          <a href="?tab=usuarios" class="<?= tabClass($section==='usuarios') ?>">Usuarios</a>
          <a href="?tab=empresas" class="<?= tabClass($section==='empresas') ?>">Empresas</a>
        </div>
      </div>

      <?php if ($msg): ?>
        <div class="mb-4 p-3 rounded border border-[var(--border)] bg-[var(--card)]"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
        <script>
          (function(){
            try {
              const notyf = new Notyf({ duration: 2200, ripple: false, position: { x: 'right', y: 'bottom' }});
              notyf.success('<?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>');
              // Limpiar el query ?notice=... para evitar repetición al recargar
              const url = new URL(window.location.href);
              if (url.searchParams.has('notice')) {
                url.searchParams.delete('notice');
                history.replaceState(null, '', url.pathname + (url.searchParams.toString() ? '?' + url.searchParams.toString() : '') + url.hash);
              }
            } catch(_) {}
          })();
        </script>
      <?php endif; ?>

      <?php if ($section === 'perfil'): ?>
        <section class="deep-ui-card p-6">
          <h2 class="text-xl font-semibold mb-4">Perfil</h2>
          <form id="perfil-form" method="post" enctype="multipart/form-data">
            <input type="hidden" name="__section" value="perfil" />
            <input type="hidden" id="delete-avatar-flag" name="delete_avatar" value="0" />
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label class="block text-sm mb-1">Nombre</label>
                <input name="nombre" value="<?= htmlspecialchars($nombreActual, ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-[var(--text)] text-sm focus:ring-2 focus:ring-[#3034ff] focus:outline-none placeholder-[var(--text-muted)]" />
              </div>
              <div>
                <label class="block text-sm mb-1">Correo</label>
                <input value="<?= htmlspecialchars($emailActual, ENT_QUOTES, 'UTF-8') ?>" disabled class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-[var(--text)] text-sm" />
              </div>
              <div>
                <label class="block text-sm mb-1">Teléfono</label>
                <input name="telefono" value="<?= htmlspecialchars($telActual, ENT_QUOTES, 'UTF-8') ?>" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
              </div>
              <div>
                <label class="block text-sm mb-1">Avatar</label>
                <input id="avatar" type="file" name="avatar" accept="image/*" class="hidden" />
                <label for="avatar" class="inline-flex items-center gap-2 px-3 py-2 rounded-xl cursor-pointer border border-[var(--border)] bg-[var(--card)] hover:bg-[var(--primary-bg)] hover:text-[var(--primary)] transition-colors text-sm">
                  <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 5 17 10"/><line x1="12" y1="5" x2="12" y2="21"/></svg>
                  Seleccionar archivo
                </label>
                <div id="avatar-name" class="mt-1 text-xs text-[var(--text-muted)]">Ningún archivo seleccionado</div>
                <?php if (!empty($_SESSION['user_avatar'])): ?>
                  <div class="mt-2">
                    <img id="avatar-preview" src="<?= htmlspecialchars($_SESSION['user_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="Avatar actual" class="h-16 w-16 rounded-full object-cover" />
                  </div>
                  <div class="mt-2">
                    <button type="button" id="delete-avatar-btn" class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl border border-[var(--border)] bg-[var(--card)] hover:bg-red-50 dark:hover:bg-red-900/20 hover:text-red-600 transition-colors text-sm">
                      <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2"/></svg>
                      Eliminar avatar
                    </button>
                  </div>
                <?php endif; ?>
              </div>
              <!-- Modal de recorte -->
              <div id="crop-modal" class="crop-modal">
                <div class="confirm-overlay"></div>
                <div class="fixed inset-0 z-[10051] flex items-center justify-center p-4">
                  <div class="deep-ui-card crop-box p-4 relative">
                    <button id="crop-close" class="absolute top-3 right-3 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
                    <h3 class="text-lg font-semibold mb-3">Ajustar avatar</h3>
                    <div class="crop-canvas-wrap"><canvas id="crop-canvas" class="crop-canvas"></canvas></div>
                    <div class="crop-controls flex items-center justify-between">
                      <input id="crop-zoom" type="range" min="0.5" max="2" step="0.01" value="1" class="w-2/3" />
                      <div class="flex gap-2">
                        <button type="button" id="crop-cancel" class="deep-ui-button px-3 py-2 rounded-xl">Cancelar</button>
                        <button type="button" id="crop-apply" class="deep-ui-button px-3 py-2 rounded-xl">Aplicar</button>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
            <div class="mt-6">
              <button class="deep-ui-button px-4 py-2 rounded-xl">Guardar cambios</button>
            </div>
            <script>
              (function(){
                const input = document.getElementById('avatar');
                const nameEl = document.getElementById('avatar-name');
                const delBtn = document.getElementById('delete-avatar-btn');
                const delFlag = document.getElementById('delete-avatar-flag');
                const form = document.getElementById('perfil-form');
                // Crop elements
                const cropModal = document.getElementById('crop-modal');
                const cropCanvas = document.getElementById('crop-canvas');
                const cropCtx = cropCanvas ? cropCanvas.getContext('2d') : null;
                const cropZoom = document.getElementById('crop-zoom');
                const cropApply = document.getElementById('crop-apply');
                const cropCancel = document.getElementById('crop-cancel');
                const cropClose = document.getElementById('crop-close');
                let img = null; let scale = 1; let offsetX = 0; let offsetY = 0; let dragging = false; let startX=0, startY=0;

                function openCropper(file){
                  const reader = new FileReader();
                  reader.onload = e => {
                    img = new Image();
                    img.onload = () => {
                      scale = 1; offsetX = 0; offsetY = 0;
                      if (cropModal) cropModal.classList.add('show');
                      // Esperar a que el modal mida layout para dimensionar canvas y auto-ajustar la imagen
                      requestAnimationFrame(()=>{
                        // Auto-zoom para cubrir el cuadro (cover)
                        if (cropCanvas) {
                          const w = cropCanvas.clientWidth || cropCanvas.parentElement.clientWidth;
                          const h = cropCanvas.clientHeight || cropCanvas.parentElement.clientHeight;
                          const sx = w / img.width; const sy = h / img.height;
                          scale = Math.max(sx, sy);
                          if (cropZoom) cropZoom.value = String(Math.min(2, Math.max(0.5, scale)));
                          draw();
                        }
                      });
                    };
                    img.src = e.target.result;
                  };
                  reader.readAsDataURL(file);
                }
                function draw(){
                  if (!cropCanvas || !cropCtx || !img) return;
                  const w = cropCanvas.clientWidth; const h = cropCanvas.clientHeight;
                  cropCanvas.width = w; cropCanvas.height = h;
                  cropCtx.fillStyle = '#0f172a'; cropCtx.fillRect(0,0,w,h);
                  const imgW = img.width * scale; const imgH = img.height * scale;
                  const cx = w/2 + offsetX; const cy = h/2 + offsetY;
                  cropCtx.drawImage(img, cx - imgW/2, cy - imgH/2, imgW, imgH);
                }
                function closeCropper(){ if (cropModal) cropModal.classList.remove('show'); }
                if (cropCanvas) {
                  cropCanvas.addEventListener('mousedown', e=>{ dragging=true; startX=e.clientX; startY=e.clientY; });
                  window.addEventListener('mouseup', ()=> dragging=false);
                  window.addEventListener('mousemove', e=>{ if(!dragging) return; offsetX += (e.clientX-startX); offsetY += (e.clientY-startY); startX=e.clientX; startY=e.clientY; draw(); });
                }
                if (cropZoom) cropZoom.addEventListener('input', function(){ scale = parseFloat(this.value); draw(); });
                if (cropCancel) cropCancel.addEventListener('click', closeCropper);
                if (cropClose) cropClose.addEventListener('click', closeCropper);
                if (cropApply) cropApply.addEventListener('click', function(){
                  if (!cropCanvas) return;
                  cropCanvas.toBlob(blob => {
                    const dt = new DataTransfer();
                    const file = new File([blob], 'avatar-crop.png', { type: 'image/png' });
                    dt.items.add(file);
                    input.files = dt.files;
                    const f = input.files && input.files[0];
                    nameEl.textContent = f ? f.name : 'Ningún archivo seleccionado';
                    const preview = document.getElementById('avatar-preview');
                    if (preview) {
                      const url = URL.createObjectURL(file);
                      preview.src = url;
                    }
                    closeCropper();
                  }, 'image/png');
                });
                if (input && nameEl) {
                  input.addEventListener('change', function(){
                    const f = this.files && this.files[0];
                    nameEl.textContent = f ? f.name : 'Ningún archivo seleccionado';
                    if (f) { openCropper(f); }
                    if (delFlag) delFlag.value = '0';
                  });
                }
                if (delBtn && delFlag && form) {
                  delBtn.addEventListener('click', function(){
                    const overlay = document.createElement('div');
                    overlay.className = 'confirm-overlay';
                    document.body.appendChild(overlay);
                    const notyf = new Notyf({ duration: 0, ripple: false, dismissible: false, position: { x: 'center', y: 'center' } });
                    const html = `
                      <div class="text-sm text-center">
                        <div class="flex items-center justify-center mb-3">
                          <svg xmlns=\"http://www.w3.org/2000/svg\" class=\"h-6 w-6 text-[#eab308]\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\"><path d=\"M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z\"/><line x1=\"12\" y1=\"9\" x2=\"12\" y2=\"13\"/><line x1=\"12\" y1=\"17\" x2=\"12.01\" y2=\"17\"/></svg>
                        </div>
                        <div class=\"font-medium mb-3\">¿Eliminar tu avatar actual?</div>
                        <div class=\"flex justify-center gap-3 logout-actions\">
                          <button id=\"confirm-delavatar\" class=\"deep-ui-button px-4 py-2 rounded-lg\">Eliminar</button>
                          <button id=\"cancel-delavatar\" class=\"deep-ui-button px-4 py-2 rounded-lg\">Cancelar</button>
                        </div>
                      </div>`;
                    const notif = notyf.open({ type: 'warning', message: html });
                    setTimeout(() => {
                      const ok = document.getElementById('confirm-delavatar');
                      const cancel = document.getElementById('cancel-delavatar');
                      const closeAll = () => { try { notyf.dismiss(notif); } catch(e) {} if (overlay && overlay.parentNode) overlay.remove(); };
                      if (ok) ok.addEventListener('click', () => { delFlag.value = '1'; closeAll(); form.requestSubmit(); });
                      if (cancel) cancel.addEventListener('click', closeAll);
                      overlay.addEventListener('click', closeAll);
                    }, 0);
                  });
                }
              })();
            </script>
          </form>
        </section>
      <?php elseif ($section === 'seguridad'): ?>
        <section class="deep-ui-card p-6">
          <h2 class="text-xl font-semibold mb-4">Seguridad</h2>
          <form method="post">
            <input type="hidden" name="__section" value="seguridad" />
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label class="block text-sm mb-1">Contraseña actual</label>
                <input type="password" name="password_actual" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
              </div>
              <div>
                <label class="block text-sm mb-1">Nueva contraseña</label>
                <input type="password" name="password_nueva" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
              </div>
              <div>
                <label class="block text-sm mb-1">Repite la nueva contraseña</label>
                <input type="password" name="password_repite" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
              </div>
            </div>
            <div class="mt-6">
              <button class="deep-ui-button px-4 py-2 rounded-xl">Actualizar contraseña</button>
            </div>
          </form>
        </section>
      <?php elseif ($section === 'usuarios'): ?>
        <section class="deep-ui-card p-0 overflow-hidden">
          <div class="p-6 border-b border-[var(--border)] flex items-center justify-between gap-3 flex-wrap">
            <h2 class="text-xl font-semibold">Usuarios</h2>
            <div class="ml-auto flex items-center gap-2">
              <?php if ($isAdmin): ?>
              <button id="users-create-toggle" class="deep-ui-button px-3 py-1.5 rounded-xl inline-flex items-center gap-2">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Agregar usuario
              </button>
              <?php endif; ?>
              <button id="users-filter-toggle" class="deep-ui-button px-3 py-1.5 rounded-xl inline-flex items-center gap-2">
              <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
              Filtro
              </button>
            </div>
          </div>
          <?php if ($isAdmin): ?>
          <!-- Modal para crear usuario -->
          <div id="users-create-modal" class="hidden">
            <div class="confirm-overlay"></div>
            <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
              <div class="deep-ui-card w-full max-w-xl p-4 relative">
                <button id="users-create-close" class="absolute top-3 right-3 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
                <h3 class="text-lg font-semibold mb-3">Agregar usuario</h3>
                <form id="users-create-form" method="post" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <input type="hidden" name="__section" value="usuarios_create" />
                  <div class="sm:col-span-2">
                    <label class="block text-sm mb-1">Nombre</label>
                    <input id="create-name" name="nombre" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
                  </div>
                  <div>
                    <label class="block text-sm mb-1">Correo</label>
                    <input type="email" name="email" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
                  </div>
                  <div>
                    <label class="block text-sm mb-1">Teléfono</label>
                    <input name="telefono" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" />
                  </div>
                  <div>
                    <label class="block text-sm mb-1">Rol</label>
                    <select name="rol" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                      <option value="tecnico">Tecnico</option>
                      <option value="admin">Admin</option>
                    </select>
                  </div>
                  <div>
                    <label class="block text-sm mb-1">Contraseña</label>
                    <input type="password" name="password" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm" required />
                  </div>
                  <div class="sm:col-span-2 flex justify-end gap-2 mt-2">
                    <button type="button" id="users-create-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
                    <button class="deep-ui-button px-4 py-2 rounded-xl">Crear</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
          <?php endif; ?>
          <div id="users-filter-panel" class="px-6 pb-4 hidden">
            <form id="users-filter-form" method="get" class="deep-ui-card p-3 grid grid-cols-1 sm:grid-cols-[1fr_auto] gap-2">
              <input type="hidden" name="tab" value="usuarios" />
              <input id="users-filter-input" type="text" name="q" value="<?= htmlspecialchars((string)($_GET['q'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Buscar por nombre" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full" />
              <div class="flex gap-2">
                <button class="deep-ui-button px-4 py-2 rounded-xl w-full sm:w-auto">Aplicar</button>
                <button id="users-filter-clear" type="button" class="deep-ui-button px-4 py-2 rounded-xl w-full sm:w-auto">Limpiar</button>
              </div>
            </form>
          </div>
          <div class="p-4 overflow-x-auto">
            <?php
              $users = [];
              try {
                $db = $db ?? (new Database())->getConnection();
                $term = trim((string)($_GET['q'] ?? ''));
                if ($term !== '') {
                  $stmt = $db->prepare('SELECT id, nombre, email, telefono, rol, avatar, creado_en FROM usuarios WHERE nombre LIKE :t ORDER BY id DESC');
                  $stmt->execute([':t' => "%$term%"]);
                  $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
                } else {
                  $q = $db->query('SELECT id, nombre, email, telefono, rol, avatar, creado_en FROM usuarios ORDER BY id DESC');
                  $users = $q->fetchAll(PDO::FETCH_ASSOC);
                }
              } catch (Throwable $e) { $users = []; }
            ?>
            <table class="hidden md:table min-w-full text-sm">
              <thead class="text-left text-[var(--text-muted)]">
                <tr>
                  <th class="py-2 pr-3">Usuario</th>
                  <th class="py-2 pr-3">Email</th>
                  <th class="py-2 pr-3">Rol</th>
                  <th class="py-2 pr-3">Teléfono</th>
                  <th class="py-2 pr-3">Creado</th>
                  <th class="py-2 pr-3"></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($users as $u): ?>
                  <?php
                    $nameParts = preg_split('/\s+/', trim((string)$u['nombre']));
                    $first = $nameParts[0] ?? '';
                    $last  = $nameParts[count($nameParts)-1] ?? '';
                    $initials = mb_strtoupper(mb_substr($first,0,1) . ($last!==$first ? mb_substr($last,0,1) : ''));
                  ?>
                  <tr class="border-t border-[var(--border)]">
                    <td class="py-2 pr-3">
                      <div class="flex items-center gap-2">
                        <?php if (!empty($u['avatar'])): ?>
                          <img src="<?= htmlspecialchars($u['avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($u['nombre'], ENT_QUOTES, 'UTF-8') ?>" class="h-8 w-8 rounded-full object-cover" />
                        <?php else: ?>
                          <div class="h-8 w-8 rounded-full bg-[var(--accent)] flex items-center justify-center text-[var(--text-muted)] text-xs font-medium"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                        <span class="font-medium"><?= htmlspecialchars($u['nombre'], ENT_QUOTES, 'UTF-8') ?></span>
                      </div>
                    </td>
                    <td class="py-2 pr-3 truncate max-w-[180px]"><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3"><span class="badge badge-gray"><?= htmlspecialchars($u['rol'], ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td class="py-2 pr-3"><?= htmlspecialchars((string)$u['telefono'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3 text-xs text-[var(--text-muted)]"><?= htmlspecialchars((string)$u['creado_en'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3 text-right">
                      <a href="usuario.php?id=<?= (int)$u['id'] ?>" class="deep-ui-button px-2 py-1 rounded-lg">Ver</a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>

            <!-- Tarjetas responsive para móvil -->
            <div class="md:hidden grid grid-cols-1 gap-3">
              <?php foreach ($users as $u): ?>
                <?php
                  $nameParts = preg_split('/\s+/', trim((string)$u['nombre']));
                  $first = $nameParts[0] ?? '';
                  $last  = $nameParts[count($nameParts)-1] ?? '';
                  $initials = mb_strtoupper(mb_substr($first,0,1) . ($last!==$first ? mb_substr($last,0,1) : ''));
                ?>
                <div class="deep-ui-card p-3">
                  <div class="flex items-center gap-3">
                    <?php if (!empty($u['avatar'])): ?>
                      <img src="<?= htmlspecialchars($u['avatar'], ENT_QUOTES, 'UTF-8') ?>" class="h-10 w-10 rounded-full object-cover" alt="Avatar" />
                    <?php else: ?>
                      <div class="h-10 w-10 rounded-full bg-[var(--accent)] flex items-center justify-center text-[var(--text-muted)] text-sm font-medium"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></div>
                    <?php endif; ?>
                    <div class="min-w-0">
                      <div class="font-medium truncate"><?= htmlspecialchars($u['nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div class="text-xs text-[var(--text-muted)] truncate"><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <a href="usuario.php?id=<?= (int)$u['id'] ?>" class="ml-auto deep-ui-button px-3 py-1.5 rounded-lg">Ver</a>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </section>
        <script>
          (function(){
            const panel = document.getElementById('users-filter-panel');
            const form = document.getElementById('users-filter-form');
            const input = document.getElementById('users-filter-input');
            const toggle = document.getElementById('users-filter-toggle');
            const clearBtn = document.getElementById('users-filter-clear');
            const createToggle = document.getElementById('users-create-toggle');
            const createModal = document.getElementById('users-create-modal');
            const createClose = document.getElementById('users-create-close');
            const createCancel = document.getElementById('users-create-cancel');
            const createName = document.getElementById('create-name');
            if (!panel || !form || !input) return;
            const url = new URL(window.location.href);
            const hasQ = (url.searchParams.get('q') || '').trim() !== '';
            if (hasQ) { panel.classList.remove('hidden'); }
            if (toggle) {
              toggle.addEventListener('click', function(){
                panel.classList.toggle('hidden');
                if (!panel.classList.contains('hidden')) { input.focus(); }
              });
            }
            if (clearBtn) {
              clearBtn.addEventListener('click', function(){
                input.value = '';
                form.requestSubmit();
              });
            }
            input.addEventListener('keydown', function(e){ if (e.key === 'Enter') { e.preventDefault(); form.requestSubmit(); } });
            if (createToggle && createModal) {
              const openModal = () => { createModal.classList.remove('hidden'); if (createName) setTimeout(()=>createName.focus(), 0); };
              const closeModal = () => { createModal.classList.add('hidden'); };
              createToggle.addEventListener('click', openModal);
              if (createClose) createClose.addEventListener('click', closeModal);
              if (createCancel) createCancel.addEventListener('click', closeModal);
              // cerrar con ESC
              document.addEventListener('keydown', function esc(e){ if (!createModal.classList.contains('hidden') && e.key==='Escape'){ closeModal(); } });
              // cerrar click fuera (overlay)
              createModal.addEventListener('click', function(e){ if (e.target === createModal) { closeModal(); } });
            }
          })();
        </script>
      <?php else: ?>
        <section class="deep-ui-card p-0 overflow-hidden">
          <div class="p-6 border-b border-[var(--border)] flex items-center justify-between gap-3 flex-wrap">
            <h2 class="text-xl font-semibold">Empresas</h2>
            <div class="ml-auto flex items-center gap-2">
              <?php if ($isAdmin): ?>
              <button id="companies-create-toggle" class="deep-ui-button px-3 py-1.5 rounded-xl inline-flex items-center gap-2">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Agregar empresa
              </button>
              <?php endif; ?>
              <button id="companies-filter-toggle" class="deep-ui-button px-3 py-1.5 rounded-xl inline-flex items-center gap-2">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                Filtro
              </button>
            </div>
          </div>
          <?php if ($isAdmin): ?>
          <!-- Modal crear empresa -->
          <div id="companies-create-modal" class="hidden">
            <div class="confirm-overlay"></div>
            <div class="fixed inset-0 z-[10001] flex items-center justify-center p-4">
              <div class="deep-ui-card w-full max-w-2xl p-4 relative">
                <button id="companies-create-close" class="absolute top-3 right-3 deep-ui-button p-2 rounded-lg" aria-label="Cerrar">×</button>
                <h3 class="text-lg font-semibold mb-3">Agregar empresa</h3>
                <form method="post" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <input type="hidden" name="__section" value="empresas_create" />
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
                  <div class="sm:col-span-2">
                    <label class="block text-sm mb-1">Estado</label>
                    <select name="estado" class="w-full pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm">
                      <option value="activo">Activo</option>
                      <option value="inactivo">Inactivo</option>
                    </select>
                  </div>
                  <div class="sm:col-span-2 flex justify-end gap-2 mt-2">
                    <button type="button" id="companies-create-cancel" class="deep-ui-button px-4 py-2 rounded-xl">Cancelar</button>
                    <button class="deep-ui-button px-4 py-2 rounded-xl">Crear</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
          <?php endif; ?>
          <div id="companies-filter-panel" class="px-6 pb-4 hidden">
            <form method="get" class="deep-ui-card p-3 grid grid-cols-1 sm:grid-cols-[1fr_auto] gap-2">
              <input type="hidden" name="tab" value="empresas" />
              <input type="text" name="q_emp" value="<?= htmlspecialchars((string)($_GET['q_emp'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Buscar por nombre o RUT" class="pl-3 pr-3 py-2 rounded-xl bg-[var(--accent)] border-0 text-sm w-full" />
              <div>
                <button class="deep-ui-button px-4 py-2 rounded-xl">Aplicar</button>
              </div>
            </form>
          </div>
          <div class="p-4 overflow-x-auto">
            <?php
              $companies = [];
              try {
                $db = $db ?? (new Database())->getConnection();
                $term = trim((string)($_GET['q_emp'] ?? ''));
                if ($term !== '') {
                  $stmt = $db->prepare('SELECT id, nombre, rut, email_contacto, telefono, estado, fecha_creacion FROM empresas WHERE nombre LIKE :t OR rut LIKE :t ORDER BY id DESC');
                  $stmt->execute([':t' => "%$term%"]);
                  $companies = $stmt->fetchAll(PDO::FETCH_ASSOC);
                } else {
                  $q = $db->query('SELECT id, nombre, rut, email_contacto, telefono, estado, fecha_creacion FROM empresas ORDER BY id DESC');
                  $companies = $q->fetchAll(PDO::FETCH_ASSOC);
                }
              } catch (Throwable $e) { $companies = []; }
            ?>
            <table class="hidden md:table min-w-full text-sm">
              <thead class="text-left text-[var(--text-muted)]">
                <tr>
                  <th class="py-2 pr-3">Nombre</th>
                  <th class="py-2 pr-3">RUT</th>
                  <th class="py-2 pr-3">Correo</th>
                  <th class="py-2 pr-3">Teléfono</th>
                  <th class="py-2 pr-3">Estado</th>
                  <th class="py-2 pr-3">Creado</th>
                  <th class="py-2 pr-3"></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($companies as $c): ?>
                   <?php
                     $estadoRaw = trim((string)$c['estado']);
                     if ($estadoRaw === '') { $estadoRaw = 'activa'; }
                     $isActiva = strtolower($estadoRaw) === 'activa';
                     $estadoLabel = $estadoRaw; // muestra tal cual (activa/inactiva)
                     $estadoClass = $isActiva ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-slate-200 text-slate-700 dark:bg-slate-700/40 dark:text-slate-200';
                   ?>
                  <tr class="border-t border-[var(--border)]">
                    <td class="py-2 pr-3 font-medium truncate max-w-[220px]"><?= htmlspecialchars($c['nombre'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3"><?= htmlspecialchars($c['rut'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3 truncate max-w-[200px]"><?= htmlspecialchars($c['email_contacto'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3"><?= htmlspecialchars((string)$c['telefono'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3"><span class="badge <?= $estadoClass ?>"><?= htmlspecialchars($estadoLabel, ENT_QUOTES, 'UTF-8') ?></span></td>
                    <td class="py-2 pr-3 text-xs text-[var(--text-muted)]"><?= htmlspecialchars((string)$c['fecha_creacion'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="py-2 pr-3 text-right"><a href="empresa.php?id=<?= (int)$c['id'] ?>" class="deep-ui-button px-2 py-1 rounded-lg">Ver</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
            <div class="md:hidden grid grid-cols-1 gap-3">
              <?php foreach ($companies as $c): ?>
                <div class="deep-ui-card p-3">
                  <div class="flex items-center gap-3">
                    <div class="min-w-0">
                      <div class="font-medium truncate"><?= htmlspecialchars($c['nombre'], ENT_QUOTES, 'UTF-8') ?></div>
                      <div class="text-xs text-[var(--text-muted)] truncate"><?= htmlspecialchars($c['rut'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <a href="empresa.php?id=<?= (int)$c['id'] ?>" class="ml-auto deep-ui-button px-3 py-1.5 rounded-lg">Ver</a>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </section>
        <script>
          (function(){
            const cFilterToggle = document.getElementById('companies-filter-toggle');
            const cFilterPanel = document.getElementById('companies-filter-panel');
            if (cFilterToggle && cFilterPanel) {
              cFilterToggle.addEventListener('click', () => cFilterPanel.classList.toggle('hidden'));
            }
            const cCreateToggle = document.getElementById('companies-create-toggle');
            const cCreateModal = document.getElementById('companies-create-modal');
            const cCreateClose = document.getElementById('companies-create-close');
            const cCreateCancel = document.getElementById('companies-create-cancel');
            if (cCreateToggle && cCreateModal) {
              const open = () => cCreateModal.classList.remove('hidden');
              const close = () => cCreateModal.classList.add('hidden');
              cCreateToggle.addEventListener('click', open);
              if (cCreateClose) cCreateClose.addEventListener('click', close);
              if (cCreateCancel) cCreateCancel.addEventListener('click', close);
              cCreateModal.addEventListener('click', (e)=>{ if (e.target === cCreateModal) close(); });
            }
          })();
        </script>
      <?php endif; ?>
    </main>
  </body>
</html>


