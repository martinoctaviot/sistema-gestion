<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

require_once __DIR__ . '/config/database.php';

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $nombre = trim($_POST['nombre'] ?? '');
  $telefono = trim($_POST['telefono'] ?? '');

  try {
    $db = (new Database())->getConnection();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $avatarPath = (string)($_SESSION['user_avatar'] ?? '');

    if (!empty($_FILES['avatar']['name']) && is_uploaded_file($_FILES['avatar']['tmp_name'])) {
      $ext = strtolower(pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION));
      $allowed = ['jpg','jpeg','png','webp'];
      if (in_array($ext, $allowed, true)) {
        $dir = __DIR__ . '/assets/avatars';
        if (!is_dir($dir)) { mkdir($dir, 0755, true); }
        $fname = 'u' . (int)$_SESSION['user_id'] . '_' . time() . '.' . $ext;
        $dest = $dir . '/' . $fname;
        if (move_uploaded_file($_FILES['avatar']['tmp_name'], $dest)) {
          // Ruta pública relativa para servir el archivo
          $avatarPath = 'assets/avatars/' . $fname;
        }
      }
    }

    $sql = 'UPDATE usuarios SET nombre = :n, telefono = :t, avatar = :a, actualizado_en = NOW() WHERE id = :id';
    $db->prepare($sql)->execute([
      ':n' => $nombre,
      ':t' => $telefono,
      ':a' => $avatarPath,
      ':id'=> (int)$_SESSION['user_id']
    ]);

    // refrescar sesión
    $_SESSION['user_nombre'] = $nombre !== '' ? $nombre : $_SESSION['user_nombre'];
    $_SESSION['user_avatar'] = $avatarPath;

    $msg = 'Perfil actualizado correctamente.';
  } catch (Throwable $e) {
    $msg = 'No se pudo actualizar el perfil.';
  }
}

// Datos actuales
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
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Perfil</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <main class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
      <div class="deep-ui-card p-6 mb-6">
        <h1 class="text-2xl font-bold mb-2">Perfil</h1>
        <p class="text-[var(--text-muted)]">Actualiza tu información y tu avatar.</p>
      </div>

      <?php if ($msg): ?>
        <div class="mb-4 p-3 rounded border border-[var(--border)] bg-[var(--card)]"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <form class="deep-ui-card p-6" method="post" enctype="multipart/form-data">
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
            <input type="file" name="avatar" accept="image/*" class="block w-full text-sm" />
            <?php if (!empty($_SESSION['user_avatar'])): ?>
              <div class="mt-2">
                <img src="<?= htmlspecialchars($_SESSION['user_avatar'], ENT_QUOTES, 'UTF-8') ?>" alt="Avatar actual" class="h-16 w-16 rounded-full object-cover" />
              </div>
            <?php endif; ?>
          </div>
        </div>

        <div class="mt-6">
          <button class="deep-ui-button px-4 py-2 rounded-xl">Guardar cambios</button>
        </div>
      </form>
    </main>
  </body>
</html>


