<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$error = $_SESSION['login_error'] ?? '';
unset($_SESSION['login_error']);
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Acceso · Telnext</title>
  <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>

  <main class="wrap">
    <section class="card" role="dialog" aria-labelledby="title">
      <header class="head">
        <img class="logo" src="assets/logo/logo.png?v=<?= time() ?>" alt="Logo Telnext">
        <h1 id="title" class="brand">TELNEXT</h1>
        <p class="sub">Sistema de Gestión</p>
      </header>

      <?php if ($error): ?>
        <div class="alert" role="alert">
          <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
      <?php endif; ?>

      <form class="form" action="auth_login.php" method="post" autocomplete="on" novalidate>
        <div class="field">
          <label for="email">Correo electrónico</label>
          <input type="email" id="email" name="email" placeholder="tucorreo@telnext.cl" required>
        </div>

        <div class="field">
          <label for="password">Contraseña</label>
          <div class="pwd">
            <input type="password" id="password" name="password" placeholder="••••••••" required>
            <button type="button" class="eye" aria-label="Mostrar u ocultar contraseña" aria-pressed="false">
              <svg class="i i-eye" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5C7.03 5 2.74 8.11 1 12c1.74 3.89 6.03 7 11 7s9.26-3.11 11-7c-1.74-3.89-6.03-7-11-7Zm0 11a4 4 0 1 1 0-8 4 4 0 0 1 0 8Z"/></svg>
              <svg class="i i-eye-off" viewBox="0 0 24 24" aria-hidden="true"><path d="m2 5.27 1.28-1.27L20 20.72 18.73 22l-2.4-2.4A12.33 12.33 0 0 1 12 19C7.03 19 2.74 15.89 1 12a12.7 12.7 0 0 1 3.73-4.73L2 5.27ZM12 7c4.97 0 9.26 3.11 11 7a12.72 12.72 0 0 1-4.1 4.65l-2-2A8.64 8.64 0 0 0 20.1 12C18.64 9.5 15.53 8 12 8c-.69 0-1.35.08-2 .23L8.1 6.33A12.6 12.6 0 0 1 12 7Zm0 3a2 2 0 0 1 2 2c0 .32-.07.61-.19.89l-2.7-2.7c.28-.12.57-.19.89-.19Zm-4 2a4 4 0 0 0 4 4c.48 0 .93-.08 1.36-.23l-1.54-1.54A2 2 0 0 1 10 12c0-.24.04-.47.11-.69L8.23 9.43A3.95 3.95 0 0 0 8 12Z"/></svg>
            </button>
          </div>
        </div>

        <button type="submit" class="btn">Entrar</button>
      </form>

      <footer class="foot">© 2025 Telnext</footer>
    </section>
  </main>

  <script>
    (function(){
      const btn = document.querySelector('.eye');
      const input = document.getElementById('password');
      btn.addEventListener('click', () => {
        const isText = input.type === 'text';
        input.type = isText ? 'password' : 'text';
        btn.classList.toggle('on', !isText);
        btn.setAttribute('aria-pressed', String(!isText));
        input.focus();
      });

      // Mejor UX: enfocar correo si está vacío, si no, contraseña
      const email = document.getElementById('email');
      (email.value.trim() ? input : email).focus();
    })();
  </script>

</body>
</html>
