<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// Opcional: exigir login si quieres restringir estos endpoints
// if (empty($_SESSION['user_id'])) { http_response_code(401); echo json_encode([]); exit; }

header('Content-Type: application/json; charset=utf-8');

$action = (string)($_GET['__action'] ?? $_GET['action'] ?? '');

// Geocoding (buscar lugares)
if ($action === 'geocode') {
  $q = trim((string)($_GET['q'] ?? ''));
  $limit = (int)($_GET['limit'] ?? 8);
  if ($q === '' || mb_strlen($q) < 3) { echo json_encode([]); exit; }
  $limit = max(1, min(10, $limit));
  $viewbox = '-76,-17,-66,-56'; // Chile bias (left,top,right,bottom)
  $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&addressdetails=1&bounded=1&countrycodes=cl&viewbox=' . rawurlencode($viewbox) . '&limit=' . $limit . '&accept-language=es&q=' . rawurlencode($q);
  try {
    $ch = curl_init();
    curl_setopt_array($ch, [
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_TIMEOUT => 5,
      CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Accept-Language: es',
        'User-Agent: dev-requerimientos/1.0 (+contacto@telnext.cl)'
      ],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { echo json_encode([]); exit; }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) { echo json_encode([]); exit; }
    echo $resp; exit;
  } catch (Throwable $e) {
    echo json_encode([]); exit;
  }
}

// Reverse geocoding (lat,lng -> dirección)
if ($action === 'reverse') {
  $lat = (string)($_GET['lat'] ?? '');
  $lng = (string)($_GET['lng'] ?? '');
  if ($lat === '' || $lng === '') { echo json_encode(null); exit; }
  $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&accept-language=es&addressdetails=1&lat=' . rawurlencode($lat) . '&lon=' . rawurlencode($lng);
  try {
    $ch = curl_init();
    curl_setopt_array($ch, [
      CURLOPT_URL => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_TIMEOUT => 5,
      CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Accept-Language: es',
        'User-Agent: dev-requerimientos/1.0 (+contacto@telnext.cl)'
      ],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) { echo json_encode(null); exit; }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) { echo json_encode(null); exit; }
    echo $resp; exit;
  } catch (Throwable $e) {
    echo json_encode(null); exit;
  }
}

// Acción no soportada
http_response_code(400);
echo json_encode(['error' => 'Acción no válida']);
exit;
?>

