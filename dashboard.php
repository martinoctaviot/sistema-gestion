<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }

// Configurar zona horaria de Chile
date_default_timezone_set('America/Santiago');

require_once __DIR__ . '/config/database.php';

$db = new Database();
$pdo = $db->getConnection();

// (no metric cards – only charts)

// Requerimientos stats for cards
$reqTotals = [
    'total' => 0,
    'pendiente' => 0,
    'en_proceso' => 0,
    'completado' => 0,
];

// Órdenes de trabajo stats for chart
$otTotals = [
    'total' => 0,
    'pendiente' => 0,
    'en_proceso' => 0,
    'completada' => 0,
];
$topTecnicos = [];
$topClientes = [];
$lastAccessUsers = [];
try {
    // Requerimientos para las cards
    $stmt = $pdo->query("SELECT 
                            COUNT(*) AS total,
                            SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS pendiente,
                            SUM(CASE WHEN estado = 'en_proceso' THEN 1 ELSE 0 END) AS en_proceso,
                            SUM(CASE WHEN estado = 'completado' THEN 1 ELSE 0 END) AS completado
                          FROM requerimientos");
    if ($stmt) {
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $reqTotals['total'] = (int)$row['total'];
            $reqTotals['pendiente'] = (int)$row['pendiente'];
            $reqTotals['en_proceso'] = (int)$row['en_proceso'];
            $reqTotals['completado'] = (int)$row['completado'];
        }
    }

    // Órdenes de trabajo para el gráfico
    $stmt = $pdo->query("SELECT 
                            COUNT(*) AS total,
                            SUM(CASE WHEN estado = 'pendiente' THEN 1 ELSE 0 END) AS pendiente,
                            SUM(CASE WHEN estado = 'en_proceso' THEN 1 ELSE 0 END) AS en_proceso,
                            SUM(CASE WHEN estado = 'completada' THEN 1 ELSE 0 END) AS completada
                          FROM ordenes_trabajo");
    if ($stmt) {
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $otTotals['total'] = (int)$row['total'];
            $otTotals['pendiente'] = (int)$row['pendiente'];
            $otTotals['en_proceso'] = (int)$row['en_proceso'];
            $otTotals['completada'] = (int)$row['completada'];
        }
    }

    // Top técnicos: suma de (OT creadas por el usuario) + (OT donde fue técnico)
    $stmt = $pdo->query("SELECT u.id AS id, u.nombre AS nombre, u.avatar AS avatar,
                                COUNT(DISTINCT ot.id) + COUNT(DISTINCT ott.orden_trabajo_id) AS cantidad
                          FROM usuarios u
                          LEFT JOIN ordenes_trabajo ot ON ot.creado_por = u.id
                          LEFT JOIN orden_trabajo_tecnicos ott ON ott.tecnico_id = u.id
                          GROUP BY u.id
                          HAVING cantidad > 0
                          ORDER BY cantidad DESC
                          LIMIT 5");
    $topTecnicos = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    // Top clientes (empresas) por órdenes de trabajo
    $stmt = $pdo->query("SELECT e.nombre AS nombre, COUNT(*) AS cantidad
                          FROM ordenes_trabajo ot
                          JOIN empresas e ON e.id = ot.empresa_id
                          GROUP BY ot.empresa_id
                          ORDER BY cantidad DESC
                          LIMIT 5");
    $topClientes = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    // Último acceso: top 6 por última actividad
    $stmt = $pdo->query("SELECT id, nombre, email, rol, avatar, ultimo_acceso FROM usuarios WHERE ultimo_acceso IS NOT NULL ORDER BY ultimo_acceso DESC LIMIT 6");
    $lastAccessUsers = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

    // Actividad reciente: últimas órdenes de trabajo y requerimientos
    $actividadReciente = [];
    
    // Primero requerimientos
    try {
      $stmt = $pdo->query("SELECT 
                            'requerimiento' as tipo,
                            r.id,
                            r.titulo as titulo,
                            r.estado,
                            r.creado_en,
                            u.nombre as creado_por,
                            e.nombre as empresa
                          FROM requerimientos r
                          JOIN usuarios u ON u.id = r.creado_por
                          JOIN empresas e ON e.id = r.empresa_id
                          ORDER BY r.creado_en DESC
                          LIMIT 5");
      $requerimientos = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
      $actividadReciente = array_merge($actividadReciente, $requerimientos);
    } catch (Exception $e) {
      error_log("Error en requerimientos: " . $e->getMessage());
    }
    
    // Luego órdenes de trabajo
    try {
      $stmt = $pdo->query("SELECT 
                            'orden_trabajo' as tipo,
                            ot.id,
                            CONCAT('OT #', ot.numero_orden) as titulo,
                            ot.estado,
                            ot.creado_en,
                            u.nombre as creado_por,
                            e.nombre as empresa
                          FROM ordenes_trabajo ot
                          JOIN usuarios u ON u.id = ot.creado_por
                          JOIN empresas e ON e.id = ot.empresa_id
                          ORDER BY ot.creado_en DESC
                          LIMIT 5");
      $ordenes = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
      $actividadReciente = array_merge($actividadReciente, $ordenes);
    } catch (Exception $e) {
      error_log("Error en órdenes: " . $e->getMessage());
    }
    
    // Ordenar por fecha y limitar
    usort($actividadReciente, function($a, $b) {
      return strtotime($b['creado_en']) - strtotime($a['creado_en']);
    });
    $actividadReciente = array_slice($actividadReciente, 0, 8);
} catch (Throwable $e) {
}

// (no recent tables on dashboard)
?>
<!DOCTYPE html>
<html lang="es" class="light">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <link rel="icon" href="assets/logo/logo.png?v=<?= time() ?>" type="image/png">
    <title>Dashboard</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <style>
      /* Animaciones suaves para el dashboard */
      .dashboard-card {
        animation: fadeInUp 0.6s ease-out;
        transition: all 0.3s ease;
      }
      
      .dashboard-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1);
      }
      
      .dark .dashboard-card:hover {
        box-shadow: 0 8px 25px rgba(0, 0, 0, 0.3);
      }
      
      @keyframes fadeInUp {
        from {
          opacity: 0;
          transform: translateY(20px);
        }
        to {
          opacity: 1;
          transform: translateY(0);
        }
      }
      
      .metric-card {
        animation: fadeInUp 0.6s ease-out;
        animation-delay: calc(var(--delay) * 0.1s);
        transition: all 0.3s ease;
      }
      
      .metric-card:hover {
        transform: scale(1.02);
      }
      
      .chart-container {
        animation: fadeIn 0.8s ease-out;
        animation-delay: 0.3s;
        opacity: 0;
        animation-fill-mode: forwards;
      }
      
      @keyframes fadeIn {
        to { opacity: 1; }
      }
      
      .activity-item {
        animation: slideInRight 0.5s ease-out;
        animation-delay: calc(var(--index) * 0.1s);
        opacity: 0;
        animation-fill-mode: forwards;
      }
      
      @keyframes slideInRight {
        from {
          opacity: 0;
          transform: translateX(20px);
        }
        to {
          opacity: 1;
          transform: translateX(0);
        }
      }
      
      /* Mejoras de accesibilidad */
      .focus-visible:focus {
        outline: 2px solid var(--primary);
        outline-offset: 2px;
      }
      
      /* Indicador de carga */
      .loading-skeleton {
        background: linear-gradient(90deg, var(--accent) 25%, var(--border) 50%, var(--accent) 75%);
        background-size: 200% 100%;
        animation: loading 1.5s infinite;
      }
      
      @keyframes loading {
        0% { background-position: 200% 0; }
        100% { background-position: -200% 0; }
      }
    </style>
  </head>
  <body class="flex flex-col md:flex-row font-[Plus_Jakarta_Sans]">
    <?php require __DIR__ . '/includes/sidebar/sidebar-part.php'; ?>

    <div class="flex-1 p-4 md:p-10 pt-0 md:pt-10">
      <div class="deep-ui-card p-6 mb-6">
        <h1 class="text-2xl font-bold mb-2">Bienvenido al Dashboard</h1>
        <p class="text-[var(--text-muted)]">Resumen de actividad y métricas clave.</p>
      </div>

      <div class="grid grid-cols-3 gap-2 sm:gap-3 mb-6">
        <div class="deep-ui-card p-2 sm:p-3">
          <div class="flex flex-col items-center text-center">
            <div class="p-1.5 rounded-lg mb-1" style="background:#ff0080;color:white;">
              <i data-feather="alert-circle" class="h-3 w-3 sm:h-4 sm:w-4"></i>
            </div>
            <h3 class="font-medium text-xs sm:text-sm">Req. Pendientes</h3>
            <p class="text-lg sm:text-xl font-bold" style="color: var(--text);"><?php echo (int)$reqTotals['pendiente']; ?></p>
          </div>
        </div>
        <div class="deep-ui-card p-2 sm:p-3">
          <div class="flex flex-col items-center text-center">
            <div class="p-1.5 rounded-lg mb-1" style="background:#00bfff;color:white;">
              <i data-feather="activity" class="h-3 w-3 sm:h-4 sm:w-4"></i>
            </div>
            <h3 class="font-medium text-xs sm:text-sm">Req. En Proceso</h3>
            <p class="text-lg sm:text-xl font-bold" style="color: var(--text);"><?php echo (int)$reqTotals['en_proceso']; ?></p>
          </div>
        </div>
        <div class="deep-ui-card p-2 sm:p-3">
          <div class="flex flex-col items-center text-center">
            <div class="p-1.5 rounded-lg mb-1" style="background:#00ff80;color:white;">
              <i data-feather="check-circle" class="h-3 w-3 sm:h-4 sm:w-4"></i>
            </div>
            <h3 class="font-medium text-xs sm:text-sm">Req. Completados</h3>
            <p class="text-lg sm:text-xl font-bold" style="color: var(--text);"><?php echo (int)$reqTotals['completado']; ?></p>
          </div>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 lg:gap-6 mb-6">
        <!-- Estado de Órdenes de Trabajo (izquierda) -->
        <div class="deep-ui-card p-4">
          <div class="flex items-center justify-between mb-3">
            <h3 class="font-medium">Estado de Órdenes de Trabajo</h3>
            <div class="text-sm text-[var(--text-muted)]">Total: <?php echo (int)$otTotals['total']; ?></div>
            </div>
          <div class="h-56 lg:h-72 flex items-center justify-center">
            <canvas id="chartOTEstados" class="max-w-full max-h-full"></canvas>
          </div>
        </div>

        <!-- Top Técnicos (centro) -->
        <div class="deep-ui-card p-4">
          <div class="flex items-center justify-between mb-3">
            <h3 class="font-medium">Top Técnicos</h3>
          </div>
          <div class="h-56 mb-4">
            <canvas id="chartTopTecnicos"></canvas>
          </div>
          <?php if (!empty($topTecnicos)) { ?>
          <div class="space-y-2">
            <?php foreach ($topTecnicos as $tec) { 
              $displayAvatar = '';
              if (!empty($tec['avatar'])) {
                $isFull = str_starts_with($tec['avatar'], 'http') || str_starts_with($tec['avatar'], 'assets/');
                $displayAvatar = $isFull ? $tec['avatar'] : ('assets/avatars/' . $tec['avatar']);
              }
              $nameParts = preg_split('/\s+/', trim((string)$tec['nombre']));
              $first = $nameParts[0] ?? '';
              $last  = $nameParts[count($nameParts)-1] ?? '';
              $initials = mb_strtoupper(mb_substr($first,0,1) . ($last!==$first ? mb_substr($last,0,1) : ''));
            ?>
            <div class="flex items-center justify-between">
              <div class="flex items-center min-w-0">
                <?php if ($displayAvatar !== '') { ?>
                  <img src="<?php echo htmlspecialchars($displayAvatar); ?>" alt="<?php echo htmlspecialchars($tec['nombre']); ?>" class="w-8 h-8 rounded-full mr-3 object-cover" />
                <?php } else { ?>
                  <div class="w-8 h-8 rounded-full bg-[var(--accent)] flex items-center justify-center text-[var(--text-muted)] text-xs font-medium mr-3"><?php echo htmlspecialchars($initials); ?></div>
                <?php } ?>
                <span class="truncate"><?php echo htmlspecialchars($tec['nombre']); ?></span>
              </div>
              <span class="text-sm text-[var(--text-muted)]"><?php echo (int)$tec['cantidad']; ?></span>
            </div>
            <?php } ?>
          </div>
          <?php } ?>
        </div>

        <!-- Último acceso (derecha) -->
        <div class="deep-ui-card p-4">
          <div class="flex items-center justify-between mb-3">
            <h3 class="font-medium">Último acceso</h3>
            <a href="configuracion.php?tab=usuarios" class="text-sm text-[var(--primary)]">Ver todos</a>
          </div>
          <div class="divide-y divide-[var(--border)]">
            <?php if (!empty($lastAccessUsers)) { foreach ($lastAccessUsers as $u) { 
              $avatar='';
              if (!empty($u['avatar'])) { $isFull = str_starts_with($u['avatar'], 'http') || str_starts_with($u['avatar'], 'assets/'); $avatar = $isFull ? $u['avatar'] : ('assets/avatars/' . $u['avatar']); }
              $parts = preg_split('/\\s+/', trim((string)$u['nombre']));
              $fi = $parts[0] ?? ''; $la = $parts[count($parts)-1] ?? '';
              $ini = mb_strtoupper(mb_substr($fi,0,1) . ($la!==$fi ? mb_substr($la,0,1) : ''));
            ?>
            <div class="py-2 flex items-center gap-3">
              <?php if ($avatar !== '') { ?>
                <img src="<?php echo htmlspecialchars($avatar); ?>" alt="<?php echo htmlspecialchars($u['nombre']); ?>" class="w-8 h-8 rounded-full object-cover" />
              <?php } else { ?>
                <div class="w-8 h-8 rounded-full bg-[var(--accent)] flex items-center justify-center text-[var(--text-muted)] text-xs font-medium"><?php echo htmlspecialchars($ini); ?></div>
              <?php } ?>
              <div class="min-w-0">
                <div class="truncate font-medium"><?php echo htmlspecialchars($u['nombre']); ?></div>
                <div class="truncate text-xs text-[var(--text-muted)]"><?php echo htmlspecialchars($u['email']); ?></div>
              </div>
              <div class="ml-auto text-right">
                <div class="text-xs text-[var(--text-muted)]"><?php echo htmlspecialchars((string)$u['ultimo_acceso']); ?></div>
              </div>
            </div>
            <?php } } else { ?>
              <div class="py-6 text-[var(--text-muted)] text-sm">Sin accesos recientes</div>
            <?php } ?>
          </div>
        </div>
      </div>

      <!-- Actividad Reciente -->
      <div class="deep-ui-card p-4">
        <div class="flex items-center justify-between mb-4">
          <h3 class="font-medium">Actividad Reciente</h3>
          <a href="#" class="text-sm text-[var(--primary)]">Ver todo</a>
        </div>
        <div class="space-y-3">
          
          <?php if (!empty($actividadReciente)) { foreach ($actividadReciente as $act) { 
            // Calcular tiempo transcurrido
            $fechaCreacion = new DateTime($act['creado_en']);
            $ahora = new DateTime();
            $diferencia = $ahora->diff($fechaCreacion);
            
            $tiempoTexto = '';
            if ($diferencia->days > 0) {
              $tiempoTexto = $diferencia->days == 1 ? 'hace 1 día' : 'hace ' . $diferencia->days . ' días';
            } elseif ($diferencia->h > 0) {
              $tiempoTexto = $diferencia->h == 1 ? 'hace 1 hora' : 'hace ' . $diferencia->h . ' horas';
            } elseif ($diferencia->i > 0) {
              $tiempoTexto = $diferencia->i == 1 ? 'hace 1 minuto' : 'hace ' . $diferencia->i . ' minutos';
            } else {
              $tiempoTexto = 'hace unos segundos';
            }
            
            // Determinar acción
            $accion = $act['tipo'] === 'requerimiento' ? 'creó el requerimiento' : 'creó la orden de trabajo';
            $icono = 'activity'; // Icono de actividad reciente
          ?>
          <div class="flex items-start gap-3 p-3 rounded-lg hover:bg-[var(--accent)] transition-colors">
            <div class="flex-shrink-0 mt-1">
              <div class="w-8 h-8 rounded-full bg-[var(--primary-bg)] flex items-center justify-center">
                <i data-feather="<?php echo $icono; ?>" class="h-4 w-4 text-[var(--primary)]"></i>
              </div>
            </div>
            <div class="flex-1 min-w-0">
              <p class="text-sm text-[var(--text)]">
                <span class="font-medium"><?php echo htmlspecialchars($act['creado_por']); ?></span>
                <span class="text-[var(--text-muted)]"> <?php echo $accion; ?> </span>
                <span class="font-medium">"<?php echo htmlspecialchars($act['titulo']); ?>"</span>
              </p>
              <div class="flex items-center gap-2 mt-1 text-xs text-[var(--text-muted)]">
                <span><?php echo htmlspecialchars($act['empresa']); ?></span>
                <span>•</span>
                <span><?php echo $tiempoTexto; ?></span>
              </div>
            </div>
          </div>
          <?php } } else { ?>
            <div class="text-center py-8 text-[var(--text-muted)]">
              <i data-feather="activity" class="h-8 w-8 mx-auto mb-2 opacity-50"></i>
              <p class="text-sm">No hay actividad reciente</p>
            </div>
          <?php } ?>
        </div>
      </div>
    </div>

    
    <script>
      (function(){
        const otEstadosData = {
          labels: ['Pendientes', 'En Proceso', 'Completadas'],
          values: [
            <?php echo (int)$otTotals['pendiente']; ?>,
            <?php echo (int)$otTotals['en_proceso']; ?>,
            <?php echo (int)$otTotals['completada']; ?>
          ]
        };

        const topTecnicos = <?php echo json_encode($topTecnicos, JSON_UNESCAPED_UNICODE); ?>;
        const topClientes = <?php echo json_encode($topClientes, JSON_UNESCAPED_UNICODE); ?>;

        // New palette
        const palette = {
          primary1: '#00bfff',
          primary2: '#1BCFB4',
          supp1: '#00bfff',
          supp2: '#ff0080',
          supp3: '#9E58FF'
        };

        const ctxOTEstados = document.getElementById('chartOTEstados');
        if (ctxOTEstados) {
          new Chart(ctxOTEstados, {
            type: 'pie',
            data: {
              labels: otEstadosData.labels,
              datasets: [{
                data: otEstadosData.values,
                backgroundColor: [palette.supp2, palette.supp1, palette.primary2]
              }]
            },
            options: {
              plugins: { legend: { position: 'bottom' } }
            }
          });
        }

        const ctxTec = document.getElementById('chartTopTecnicos');
        if (ctxTec) {
          new Chart(ctxTec, {
            type: 'bar',
            data: {
              labels: topTecnicos.map(t => t.nombre),
              datasets: [{
                label: 'Órdenes de trabajo',
                data: topTecnicos.map(t => Number(t.cantidad)),
                backgroundColor: palette.primary1
              }]
            },
            options: {
              plugins: { legend: { display: false } },
              scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
            }
          });
        }

      })();
    </script>
  </body>
</html>
