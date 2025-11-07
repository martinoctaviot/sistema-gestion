<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
$userName = (string)($_SESSION['user_nombre'] ?? 'Usuario');
$userEmail = (string)($_SESSION['user_email'] ?? '');
$userAvatar = (string)($_SESSION['user_avatar'] ?? '');
// Página actual para activar menú
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$isDash = ($currentPage === 'dashboard.php');
$isReq  = ($currentPage === 'requerimientos.php');
$isOT   = ($currentPage === 'ordenes_trabajo.php');
$isInv  = ($currentPage === 'inventario.php');
$isViajes = ($currentPage === 'viajes.php');
$isCfg = ($currentPage === 'configuracion.php');

// Versión del logo para evitar cache
$logoPath = __DIR__ . '/../assets/logo/logo.png';
$logoVersion = file_exists($logoPath) ? filemtime($logoPath) : time();

// Generar iniciales a partir del nombre (primer y último término)
$initials = 'U';
$trimmed = trim($userName);
if ($trimmed !== '') {
  $parts = preg_split('/\s+/', $trimmed);
  $first = $parts[0] ?? '';
  $last  = $parts[count($parts)-1] ?? '';
  $initials = mb_strtoupper(mb_substr($first, 0, 1)) . ($last !== $first ? mb_strtoupper(mb_substr($last, 0, 1)) : '');
}
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/feather-icons"></script>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.css" />
    <script src="https://cdn.jsdelivr.net/npm/notyf@3/notyf.min.js"></script>
    <title>Deep UI</title>
    <style>
      :root {
        --deep-blue:rgb(255, 0, 0);
        --deep-blue-light: #5256ff;
        --deep-blue-dark: #2428cc;
        --deep-blue-fade: rgba(48, 52, 255, 0.2);
        --deep-blue-glow: rgba(48, 52, 255, 0.3);
        
        --light-bg: #f8fafc;
        --light-card: #ffffff;
        --light-border: #e2e8f0;
        --light-text: #1e293b;
        --light-text-muted: #64748b;
        --light-primary: var(--deep-blue);
        --light-primary-bg: #ededff;
        --light-accent: #f1f5f9;
        
        --dark-bg: #080c16;
        --dark-card: #111827;
        --dark-card-hover: #1a2235;
        --dark-border: #1e2a3e;
        --dark-border-hover: #2d4056;
        --dark-text: #f1f5f9;
        --dark-text-muted: #94a3b8;
        --dark-primary: var(--deep-blue-light);
        --dark-primary-hover: #7577ff;
        --dark-primary-bg: rgba(48, 52, 255, 0.2);
        --dark-primary-glow: rgba(48, 52, 255, 0.3);
        --dark-accent: #1e293b;
        --dark-sidebar: linear-gradient(180deg, #111827 0%, #0c1322 100%);
        --dark-card-gradient: linear-gradient(145deg, #151d2e 0%, #0e1420 100%);
        --dark-highlight: rgba(255, 255, 255, 0.05);
      }

      .light {
        --bg: var(--light-bg);
        --card: var(--light-card);
        --border: var(--light-border);
        --text: var(--light-text);
        --text-muted: var(--light-text-muted);
        --primary: var(--light-primary);
        --primary-bg: var(--light-primary-bg);
        --accent: var(--light-accent);
        --sidebar-bg: var(--light-card);
        --card-gradient: var(--light-card);
        --highlight: transparent;
      }

      .dark {
        --bg: var(--dark-bg);
        --card: var(--dark-card);
        --border: var(--dark-border);
        --text: var(--dark-text);
        --text-muted: var(--dark-text-muted);
        --primary: var(--dark-primary);
        --primary-bg: var(--dark-primary-bg);
        --accent: var(--dark-accent);
        --sidebar-bg: var(--dark-sidebar);
        --card-gradient: var(--dark-card-gradient);
        --highlight: var(--dark-highlight);
      }

      body {
        font-family: 'Plus Jakarta Sans', sans-serif;
        background-color: var(--bg);
        color: var(--text);
      }
      
      .deep-ui-sidebar {
        background: var(--sidebar-bg);
        border-color: var(--border);
      }
      
      .deep-ui-card {
        background: var(--card-gradient);
        border: 1px solid var(--border);
        border-radius: 0.75rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05);
      }
      
      .dark .deep-ui-card {
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.2), 0 0 0 1px rgba(255, 255, 255, 0.05);
        backdrop-filter: blur(8px);
      }
      
      .deep-ui-button {
        background-color: var(--accent);
        color: var(--text-muted);
        transition: all 0.2s;
      }
      
      .deep-ui-button:hover {
        background-color: var(--primary-bg);
        color: var(--primary);
      }
      
      .dark .deep-ui-button:hover {
        box-shadow: 0 0 10px var(--dark-primary-glow);
      }
      
      .theme-switch {
        position: relative;
        width: 56px;
        height: 28px;
        background-color: var(--accent);
        border-radius: 14px;
        cursor: pointer;
        transition: all 0.3s;
      }
      
      .dark .theme-switch {
        background: var(--dark-accent);
        box-shadow: inset 0 0 5px rgba(0, 0, 0, 0.2);
      }
      
      .theme-switch::after {
        content: "";
        position: absolute;
        left: 4px;
        top: 4px;
        width: 20px;
        height: 20px;
        border-radius: 50%;
        background-color: var(--card);
        box-shadow: 0 2px 4px rgba(0, 0, 0, 0.2);
        transition: all 0.3s;
      }
      
      .dark .theme-switch::after {
        transform: translateX(28px);
        background: linear-gradient(135deg, var(--deep-blue-light), var(--deep-blue));
        box-shadow: 0 0 15px var(--deep-blue-glow);
      }
      
      .theme-switch::before {
        content: "☀️";
        position: absolute;
        right: 8px;
        top: 6px;
        font-size: 12px;
      }
      
      .dark .theme-switch::before {
        content: "🌙";
        left: 8px;
        right: auto;
      }
      
      .deep-ui-active {
        color: var(--primary);
        background-color: var(--primary-bg);
        position: relative;
        overflow: hidden;
      }
      
      .dark .deep-ui-active {
        box-shadow: 0 0 15px var(--dark-primary-glow);
      }
      
      .dark .deep-ui-active::before {
        content: "";
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 1px;
        background: linear-gradient(90deg, transparent, var(--dark-primary), transparent);
      }
      
      .deep-ui-active::after {
        content: "";
        position: absolute;
        left: 0;
        top: 0;
        bottom: 0;
        width: 3px;
        background-color: var(--primary);
      }
      
      .deep-ui-icon-bg {
        background-color: var(--accent);
        color: var(--text-muted);
      }
      
      .dark .deep-ui-icon-bg {
        background-color: rgba(30, 41, 59, 0.8);
        color: var(--dark-text-muted);
      }
      
      .deep-ui-heading {
        color: var(--text-muted);
      }
      
      .badge {
        border-radius: 9999px;
        padding: 0.125rem 0.5rem;
        font-size: 0.75rem;
        font-weight: 500;
      }
      
      .badge-primary {
        background-color: var(--primary-bg);
        color: var(--primary);
      }
      
      .dark .badge-primary {
        background-color: var(--deep-blue-fade);
        color: #a5a6ff;
        border: 1px solid rgba(48, 52, 255, 0.3);
      }
      
      .badge-gray {
        background-color: var(--accent);
        color: var(--text-muted);
      }
      
      .dark .badge-gray {
        background-color: rgba(30, 41, 59, 0.8);
        border: 1px solid rgba(71, 85, 105, 0.3);
      }
      
      .badge-red {
        background-color: #fee2e2;
        color: #ef4444;
      }
      
      .dark .badge-red {
        background-color: rgba(220, 38, 38, 0.2);
        color: #fca5a5;
        border: 1px solid rgba(220, 38, 38, 0.3);
      }
      
      .dark .menu-item-hover:hover {
        background: rgba(71, 85, 105, 0.2);
        backdrop-filter: blur(1px);
        box-shadow: 0 0 10px rgba(0, 0, 0, 0.1);
        border: 1px solid var(--dark-border-hover);
      }
      
      .dark .avatar-ring {
        position: relative;
      }
      
      .dark .avatar-ring::before {
        content: "";
        position: absolute;
        inset: -2px;
        border-radius: 9999px;
        padding: 2px;
        background: linear-gradient(135deg, var(--deep-blue), var(--deep-blue-light), transparent 60%);
        mask: linear-gradient(#fff 0 0) content-box, linear-gradient(#fff 0 0);
        -webkit-mask: linear-gradient(#fff 0 0) content-box, linear-gradient(#fff 0 0);
        -webkit-mask-composite: xor;
        mask-composite: exclude;
      }
      
      .dark .overlay-blur {
        backdrop-filter: blur(1px);      
        background: rgba(8, 12, 22, 0.8);
      }
      /* Notyf override: centro de pantalla y tema oscuro */
      .notyf { position: fixed !important; inset: 0 !important; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 10000 !important; }
      .notyf__wrapper { width: 100%; display: flex; align-items: center; justify-content: center; pointer-events: auto; margin: 0 !important; }
      .notyf__toast { background: #0f172a !important; color: #e5e7eb !important; border: 1px solid #1e293b !important; box-shadow: 0 10px 30px rgba(0,0,0,.4) !important; border-radius: 14px !important; padding: 16px 18px !important; margin: 0 auto !important; max-width: 440px; width: auto; }
      .notyf__message { font-size: 0.95rem; }
      .logout-overlay { position: fixed; inset: 0; background: rgba(8,12,22,0.6); backdrop-filter: blur(4px); z-index: 9999; }
      @media (max-width: 480px) {
        .notyf__toast { width: calc(100% - 32px); max-width: 440px; margin: 0 16px !important; padding: 14px !important; }
        .logout-actions { flex-direction: column; }
        .logout-actions button { width: 100%; }
      }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <!-- Mobil Header -->
    <div class="deep-ui-sidebar py-4 px-4 flex items-center justify-between md:hidden">
      <div class="flex items-center space-x-3">
        <div class="h-8 w-auto flex items-center justify-center">
          <img src="./assets/logo/logo.png?v=<?= $logoVersion ?>" alt="TELNEXT" class="h-full w-auto object-contain" />
        </div>
        <h1 class="text-lg font-semibold">TELNEXT</h1>
      </div>
      <div class="flex items-center space-x-2">
        <button id="mobile-theme-toggle" class="theme-switch" aria-label="Cambiar tema"></button>
        <button id="mobile-menu-button" class="deep-ui-button p-2 rounded-lg">
          <i data-feather="menu" class="h-5 w-5"></i>
        </button>
      </div>
    </div>
    
    <!-- Barra lateral -->
    <div id="sidebar" class="deep-ui-sidebar transform -translate-x-full md:translate-x-0 fixed md:sticky top-0 left-0 h-screen md:h-auto md:max-h-screen overflow-hidden z-30 w-72 flex flex-col transition-transform duration-300 ease-in-out">
      <!-- Logo y marca - Tablet y escritorio -->
      <div class="px-6 py-4 hidden md:block">
        <div class="flex items-center justify-between">
          <div class="flex items-center space-x-3">
            <div class="h-10 w-auto flex items-center justify-center">
          <img src="./assets/logo/logo.png?v=<?= $logoVersion ?>" alt="TELNEXT" class="h-full w-auto object-contain" />
            </div>
            <h1 class="text-xl font-semibold">TELNEXT</h1>
          </div>
          <button id="theme-toggle" class="theme-switch" aria-label="Cambiar tema"></button>
        </div>
      </div>
      
      <!-- Encabezado móvil y botón de cierre -->
      <div class="px-4 py-3 border-b border-[var(--border)] flex items-center justify-between md:hidden">
        <div class="flex items-center space-x-3">
          <div class="h-8 w-auto flex items-center justify-center">
          <img src="./assets/logo/logo.png?v=<?= $logoVersion ?>" alt="TELNEXT" class="h-full w-auto object-contain" />
          </div>
          <h1 class="text-lg font-semibold">TELNEXT</h1>
        </div>
        <button id="close-sidebar" class="deep-ui-button p-2 rounded-lg">
          <i data-feather="x" class="h-5 w-5"></i>
        </button>
      </div>
      
      <!-- Perfil de usuario (traslada aquí, reemplaza búsqueda) -->
      <div class="px-6 py-3">
        <div class="deep-ui-card p-3 rounded-xl flex items-center dark:backdrop-blur-sm">
          <div class="relative flex-shrink-0 avatar-ring">
            <?php if ($userAvatar !== ''): ?>
              <img src="<?= htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?>" class="w-10 h-10 rounded-full object-cover" />
            <?php else: ?>
              <div class="w-10 h-10 bg-[#ffe9e9] dark:bg-[rgba(225,6,0,0.2)] rounded-full flex items-center justify-center">
                <span class="text-[var(--deep-blue)] dark:text-[#fca5a5] font-medium"><?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?></span>
              </div>
            <?php endif; ?>
            <div class="absolute bottom-0 right-0 w-3 h-3 bg-green-500 rounded-full border-2 border-[var(--card)]"></div>
          </div>
          <div class="ml-3 min-w-0 flex-1">
            <p class="text-sm font-medium truncate"><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="text-xs text-[var(--text-muted)] truncate"><?= htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8') ?></p>
          </div>
          <button id="logout-btn" class="ml-auto deep-ui-button p-1.5 rounded-lg" title="Cerrar sesión">
            <i data-feather="log-out" class="h-5 w-5"></i>
          </button>
        </div>
      </div>
      
      <!-- Navegación -->
      <div class="px-4 py-2 flex-1 overflow-y-auto">
        <!-- Menú principal -->
        <div class="mb-6">
          <span class="px-3 text-xs font-medium deep-ui-heading uppercase tracking-wider">Menú principal</span>
          
          <div class="mt-3 space-y-1">
            <a href="dashboard.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl border border-transparent dark:border-[rgba(225,6,0,0.2)] <?= $isDash ? 'deep-ui-active' : 'hover:bg-[var(--accent)] group transition-colors menu-item-hover' ?>" <?= $isDash ? 'aria-current="page"' : '' ?>>
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 dark:bg-[rgba(225,6,0,0.2)] dark:text-[#fca5a5]">
                <i data-feather="home" class="h-5 w-5"></i>
              </div>
              Dashboard
            </a>
            
            <a href="#" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="bar-chart-2" class="h-5 w-5"></i>
              </div>
              Estadísticas
              <span class="ml-auto badge badge-gray">Desarrollo</span>
            </a>
            
            <a href="#" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="folder" class="h-5 w-5"></i>
              </div>
              Proyectos
              <span class="ml-auto badge badge-gray">Desarrollo</span>
            </a>

            <a href="requerimientos.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl border border-transparent <?= $isReq ? 'deep-ui-active' : 'hover:bg-[var(--accent)] group transition-colors menu-item-hover' ?>" <?= $isReq ? 'aria-current="page"' : '' ?>>
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="clipboard" class="h-5 w-5"></i>
              </div>
              Requerimientos
            </a>

            <a href="ordenes_trabajo.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl border border-transparent <?= $isOT ? 'deep-ui-active' : 'hover:bg-[var(--accent)] group transition-colors menu-item-hover' ?>" <?= $isOT ? 'aria-current="page"' : '' ?>>
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="file-text" class="h-5 w-5"></i>
              </div>
              Órdenes de Trabajo
            </a>

            <a href="inventario.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl border border-transparent <?= $isInv ? 'deep-ui-active' : 'hover:bg-[var(--accent)] group transition-colors menu-item-hover' ?>" <?= $isInv ? 'aria-current="page"' : '' ?>>
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="box" class="h-5 w-5"></i>
              </div>
              Inventario
            </a>

            <a href="viajes.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl border border-transparent <?= $isViajes ? 'deep-ui-active' : 'hover:bg-[var(--accent)] group transition-colors menu-item-hover' ?>" <?= $isViajes ? 'aria-current="page"' : '' ?>>
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="truck" class="h-5 w-5"></i>
              </div>
              Viajes
              <span class="ml-auto badge badge-primary">Nuevo</span>
            </a>

            <a href="https://telnext.cl/invoiceplane/index.php/sessions/login" target="_blank" rel="noopener noreferrer" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="file-plus" class="h-5 w-5"></i>
              </div>
              Cotizaciones
              <span class="ml-auto badge badge-gray">Invoice</span>
            </a>

            <a href="https://telnext.cl/invoiceplane/index.php/sessions/login" target="_blank" rel="noopener noreferrer" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="file-text" class="h-5 w-5"></i>
              </div>
              Facturas
              <span class="ml-auto badge badge-gray">Invoice</span>
            </a>
          </div>
        </div>
        
        <!-- Menú de comunicación -->
        <div class="mb-6">
          <span class="px-3 text-xs font-medium deep-ui-heading uppercase tracking-wider">Comunicación</span>
          
          <div class="mt-3 space-y-1">
            <a href="#" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="message-square" class="h-5 w-5"></i>
              </div>
              Mensajes
              <span class="ml-auto badge badge-gray">Desarrollo</span>

            </a>
            
            <a href="#" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="users" class="h-5 w-5"></i>
              </div>
              Equipo
              <span class="ml-auto badge badge-gray">Desarrollo</span>
            </a>
            
            <a href="#" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="calendar" class="h-5 w-5"></i>
              </div>
              Calendario
              <span class="ml-auto badge badge-gray">Desarrollo</span>
            </a>
          </div>
        </div>
        
        <!-- Ajustes -->
        <div>
          <span class="px-3 text-xs font-medium deep-ui-heading uppercase tracking-wider">Sistema</span>
          
          <div class="mt-3 space-y-1">
          <a href="configuracion.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl border border-transparent <?= $isCfg ? 'deep-ui-active' : 'hover:bg-[var(--accent)] group transition-colors menu-item-hover' ?>" <?= $isCfg ? 'aria-current="page"' : '' ?>>
          <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="settings" class="h-5 w-5"></i>
              </div>
              Configuración
            </a>
            
            <a href="#" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="file-text" class="h-5 w-5"></i>
              </div>
              Documentos
              <span class="ml-auto badge badge-gray">Desarrollo</span>
            </a>

            <a href="cambio_logo.php" class="flex items-center px-3 py-2.5 text-sm font-medium rounded-xl hover:bg-[var(--accent)] group transition-colors menu-item-hover border border-transparent">
              <div class="p-1.5 rounded-lg deep-ui-icon-bg mr-3 group-hover:bg-[var(--primary-bg)] group-hover:text-[var(--primary)] transition-colors">
                <i data-feather="image" class="h-5 w-5"></i>
              </div>
              Cambiar logo
            </a>
          </div>
        </div>
      </div>
      
      
    </div>
    
    <!-- Capa de fondo (solo móvil) -->
    <div id="overlay" class="fixed inset-0 bg-black/20 dark:bg-black/70 backdrop-blur-sm z-20 hidden md:hidden overlay-blur"></div>
    
    
    <!-- Scripts -->
    <script>
      document.addEventListener('DOMContentLoaded', function() {
        feather.replace();
        
        // Función para cambiar el tema
        function toggleTheme() {
          const html = document.documentElement;
          if (html.classList.contains('dark')) {
            html.classList.remove('dark');
            html.classList.add('light');
            localStorage.setItem('theme', 'light');
          } else {
            html.classList.remove('light');
            html.classList.add('dark');
            localStorage.setItem('theme', 'dark');
          }
        }
        
        // Consultar la preferencia de tema del usuario
        const savedTheme = localStorage.getItem('theme');
        if (savedTheme === 'dark') {
          document.documentElement.classList.remove('light');
          document.documentElement.classList.add('dark');
        } else {
          document.documentElement.classList.remove('dark');
          document.documentElement.classList.add('light');
        }
        
        // Botones de tema
        const themeToggle = document.getElementById('theme-toggle');
        const mobileThemeToggle = document.getElementById('mobile-theme-toggle');
        
        themeToggle.addEventListener('click', toggleTheme);
        mobileThemeToggle.addEventListener('click', toggleTheme);
        
        // Elementos necesarios para el menú móvil
        const mobileMenuButton = document.getElementById('mobile-menu-button');
        const closeSidebarButton = document.getElementById('close-sidebar');
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('overlay');
        const logoutBtn = document.getElementById('logout-btn');
        
        // Abrir menú hamburguesa
        mobileMenuButton.addEventListener('click', function() {
          sidebar.classList.remove('-translate-x-full');
          overlay.classList.remove('hidden');
          document.body.classList.add('overflow-hidden');
        });
        
        // Cerrar barra lateral
        function closeSidebar() {
          sidebar.classList.add('-translate-x-full');
          overlay.classList.add('hidden');
          document.body.classList.remove('overflow-hidden');
        }
        
        closeSidebarButton.addEventListener('click', closeSidebar);
        overlay.addEventListener('click', closeSidebar);
        if (logoutBtn) {
          let logoutNotif = null;
          logoutBtn.addEventListener('click', function(){
            if (logoutNotif) return; // evitar spam
            // overlay para desenfocar el fondo
            const overlayDiv = document.createElement('div');
            overlayDiv.className = 'logout-overlay';
            document.body.appendChild(overlayDiv);
            const notyf = new Notyf({ duration: 0, ripple: false, dismissible: false, position: { x: 'center', y: 'center' } });
            const html = `
              <div class="text-sm text-center">
                <div class="flex items-center justify-center mb-3">
                  <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 text-[#eab308]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                </div>
                <div class="font-medium mb-3">¿Seguro que quieres cerrar sesión?</div>
                <div class="flex justify-center gap-3 logout-actions">
                  <button id="confirm-logout" class="deep-ui-button px-4 py-2 rounded-lg">Salir</button>
                  <button id="cancel-logout" class="deep-ui-button px-4 py-2 rounded-lg">Cancelar</button>
                </div>
              </div>`;
            logoutNotif = notyf.open({ type: 'warning', message: html });
            // Delegar acciones
            setTimeout(() => {
              const ok = document.getElementById('confirm-logout');
              const cancel = document.getElementById('cancel-logout');
              if (ok) ok.addEventListener('click', () => { window.location.href = 'logout.php'; });
              const closeAll = () => { try { notyf.dismiss(logoutNotif); } catch(e) {} logoutNotif = null; if (overlayDiv && overlayDiv.parentNode) overlayDiv.remove(); };
              if (cancel) cancel.addEventListener('click', closeAll);
              // cerrar al presionar Escape
              document.addEventListener('keydown', function esc(e){ if (e.key === 'Escape') { closeAll(); document.removeEventListener('keydown', esc); } });
              // cerrar al click fuera de la tarjeta (overlay)
              overlayDiv.addEventListener('click', closeAll);
            }, 0);
          });
        }
        
        // Comprobar al cambiar el tamaño de pantalla
        window.addEventListener('resize', function() {
          if (window.innerWidth >= 768) {
            sidebar.classList.remove('-translate-x-full');
            overlay.classList.add('hidden');
            document.body.classList.remove('overflow-hidden');
          } else {
            sidebar.classList.add('-translate-x-full');
          }
        });
      });
    </script>
  </body>
</html>