<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

// Configurar zona horaria de Chile
date_default_timezone_set('America/Santiago');

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['logo'])) {
    $file = $_FILES['logo'];
    
    // Validar archivo
    $allowedTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $maxSize = 2 * 1024 * 1024; // 2MB
    
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $message = 'Error al subir el archivo.';
        $messageType = 'error';
    } elseif (!in_array($file['type'], $allowedTypes)) {
        $message = 'Solo se permiten imágenes (JPEG, PNG, GIF, WebP).';
        $messageType = 'error';
    } elseif ($file['size'] > $maxSize) {
        $message = 'El archivo es demasiado grande (máximo 2MB).';
        $messageType = 'error';
    } else {
        // Mover archivo a assets/logo/logo.png
        $targetDir = __DIR__ . '/assets/logo/';
        $targetFile = $targetDir . 'logo.png';
        
        // Crear directorio si no existe
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        
        if (move_uploaded_file($file['tmp_name'], $targetFile)) {
            $message = 'Logo actualizado correctamente.';
            $messageType = 'success';
        } else {
            $message = 'Error al guardar la imagen.';
            $messageType = 'error';
        }
    }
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
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <title>Cambiar Logo - TELNEXT</title>
    <style>
        :root {
            --deep-blue: rgb(255, 0, 0);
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

        .notyf { position: fixed !important; inset: 0 !important; display: flex; align-items: center; justify-content: center; pointer-events: none; z-index: 10000 !important; }
        .notyf__wrapper { width: 100%; display: flex; align-items: center; justify-content: center; pointer-events: auto; margin: 0 !important; }
        .notyf__toast { background: #0f172a !important; color: #e5e7eb !important; border: 1px solid #1e293b !important; box-shadow: 0 10px 30px rgba(0,0,0,.4) !important; border-radius: 14px !important; padding: 16px 18px !important; margin: 0 auto !important; max-width: 440px; width: auto; }
        .notyf__message { font-size: 0.95rem; }
    </style>
</head>
<body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <div class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
        <div class="deep-ui-card p-6 mb-6">
            <h1 class="text-2xl font-bold mb-2">Cambiar logo</h1>
            <p class="text-[var(--text-muted)]">Sube una nueva imagen para el logo de la sidebar.</p>
        </div>

        <div class="deep-ui-card p-6">
            <form action="cambio_logo.php" method="post" enctype="multipart/form-data" class="space-y-4">
                <div>
                    <label for="logo" class="block text-sm font-medium mb-2">Seleccionar imagen</label>
                    <input type="file" id="logo" name="logo" accept="image/*" required class="block w-full text-sm text-[var(--text-muted)] file:mr-4 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-sm file:font-medium file:bg-[var(--primary-bg)] file:text-[var(--primary)] hover:file:bg-[var(--primary)] hover:file:text-white">
                </div>
                <div class="flex items-center space-x-4">
                    <button type="submit" class="deep-ui-button px-4 py-2 rounded-lg font-medium">Subir logo</button>
                    <a href="dashboard.php" class="deep-ui-button px-4 py-2 rounded-lg font-medium">Cancelar</a>
                </div>
            </form>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            feather.replace();
            
            // Tema
            const savedTheme = localStorage.getItem('theme');
            if (savedTheme === 'dark') {
                document.documentElement.classList.remove('light');
                document.documentElement.classList.add('dark');
            } else {
                document.documentElement.classList.remove('dark');
                document.documentElement.classList.add('light');
            }

            <?php if ($message): ?>
                const notyf = new Notyf({ duration: 3000, position: { x: 'center', y: 'top' } });
                notyf.open({ type: '<?php echo $messageType; ?>', message: '<?php echo addslashes($message); ?>' });
            <?php endif; ?>
        });
    </script>
</body>
</html>
