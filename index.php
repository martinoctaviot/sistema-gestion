<?php
/**
 * Punto de entrada principal del sistema Telnext
 * Maneja el enrutamiento y redirección automática
 */

// Iniciar sesión si no está iniciada
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Obtener la URL solicitada
$request_uri = $_SERVER['REQUEST_URI'];
$script_name = $_SERVER['SCRIPT_NAME'];
$path_info = parse_url($request_uri, PHP_URL_PATH);

// Remover el directorio base si existe
$base_path = dirname($script_name);
if ($base_path !== '/') {
    $path_info = substr($path_info, strlen($base_path));
}

// Limpiar la ruta
$path_info = trim($path_info, '/');

// Mapeo de rutas amigables a archivos PHP
$routes = [
    '' => 'login.php',                    // Página principal -> login
    'login' => 'login.php',
    'dashboard' => 'dashboard.php',
    'profile' => 'profile.php',
    'empresa' => 'empresa.php',
    'inventario' => 'inventario.php',
    'ordenes-trabajo' => 'ordenes_trabajo.php',
    'requerimientos' => 'requerimientos.php',
    'viajes' => 'viajes.php',
    'usuario' => 'usuario.php',
    'configuracion' => 'configuracion.php',
    'logout' => 'logout.php'
];

// Determinar qué archivo cargar
$target_file = null;

if (empty($path_info)) {
    // Si no hay ruta específica, verificar si el usuario está logueado
    if (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
        $target_file = 'dashboard.php';
    } else {
        $target_file = 'login.php';
    }
} elseif (isset($routes[$path_info])) {
    $target_file = $routes[$path_info];
} else {
    // Si la ruta no existe, mostrar error 404
    http_response_code(404);
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Página no encontrada - Telnext</title>
        <style>
            body {
                font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                margin: 0;
                padding: 0;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
            }
            .error-container {
                background: white;
                padding: 2rem;
                border-radius: 10px;
                box-shadow: 0 10px 30px rgba(0,0,0,0.2);
                text-align: center;
                max-width: 400px;
            }
            .error-code {
                font-size: 4rem;
                font-weight: bold;
                color: #667eea;
                margin: 0;
            }
            .error-message {
                color: #666;
                margin: 1rem 0;
            }
            .back-link {
                display: inline-block;
                background: #667eea;
                color: white;
                padding: 0.75rem 1.5rem;
                text-decoration: none;
                border-radius: 5px;
                margin-top: 1rem;
            }
            .back-link:hover {
                background: #5a6fd8;
            }
        </style>
    </head>
    <body>
        <div class="error-container">
            <h1 class="error-code">404</h1>
            <p class="error-message">La página que buscas no existe.</p>
            <a href="/" class="back-link">Volver al inicio</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// Si encontramos un archivo válido, incluirlo
if ($target_file && file_exists($target_file)) {
    // Verificar si el archivo requiere autenticación (excepto login y logout)
    $public_files = ['login.php', 'logout.php'];
    
    if (!in_array($target_file, $public_files)) {
        // Verificar si el usuario está autenticado
        if (empty($_SESSION['user_id'])) {
            // Redirigir al login si no está autenticado
            header('Location: /login');
            exit;
        }
    }
    
    // Incluir el archivo solicitado
    include $target_file;
} else {
    // Si el archivo no existe, mostrar error 404
    http_response_code(404);
    echo "<h1>Error 404 - Archivo no encontrado</h1>";
    echo "<p>El archivo '$target_file' no existe.</p>";
    echo "<a href='/'>Volver al inicio</a>";
}
?>
