<?php
// key-api.php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Rest of your PHP code...
// Simulated database - in production, use MySQL or other database
$database_file = __DIR__ . '/global_keys_database.json';

function loadDatabase() {
    global $database_file;
    
    if (!file_exists($database_file)) {
        // Create initial database
        $initial_data = [
            'version' => '1.0',
            'settings' => [
                'redirect_url' => 'https://your-site.com/purchase',
                'auto_expire' => true,
                'enable_logging' => true,
                'admin_password' => 'admin123'
            ],
            'keys' => [],
            'activity_logs' => [],
            'revenue' => 0,
            'created_at' => date('c')
        ];
        
        file_put_contents($database_file, json_encode($initial_data, JSON_PRETTY_PRINT));
        return $initial_data;
    }
    
    $data = file_get_contents($database_file);
    $db = json_decode($data, true);

    // Normalize admin password location so both legacy and new clients work
    if (!isset($db['settings'])) {
        $db['settings'] = [];
    }
    if (isset($db['admin_password']) && !isset($db['settings']['admin_password'])) {
        $db['settings']['admin_password'] = $db['admin_password'];
    }
    if (!isset($db['admin_password']) && isset($db['settings']['admin_password'])) {
        $db['admin_password'] = $db['settings']['admin_password'];
    }
    if (!isset($db['keys']) || !is_array($db['keys'])) {
        $db['keys'] = [];
    }
    if (!isset($db['activity_logs']) || !is_array($db['activity_logs'])) {
        $db['activity_logs'] = [];
    }

    return $db;
}

function saveDatabase($data) {
    global $database_file;
    $json = json_encode($data, JSON_PRETTY_PRINT);

    if ($json === false) {
        return false;
    }

    $result = @file_put_contents($database_file, $json, LOCK_EX);
    return $result !== false;
}

function logActivity($db, $message, $type = 'info') {
    $log_entry = [
        'timestamp' => date('c'),
        'message' => $message,
        'type' => $type
    ];
    
    $db['activity_logs'][] = $log_entry;
    
    // Keep only last 100 logs
    if (count($db['activity_logs']) > 100) {
        $db['activity_logs'] = array_slice($db['activity_logs'], -100);
    }
    
    return $db;
}

function normalizeKeyEntry($key) {
    if (!is_array($key)) return [];
    
    $normalized = $key;
    if (!isset($normalized['id'])) {
        $normalized['id'] = uniqid('key_', true);
    }
    if (isset($normalized['duration']) && !isset($normalized['duration_days'])) {
        $normalized['duration_days'] = $normalized['duration'];
    }
    if (!isset($normalized['total_uses'])) {
        $normalized['total_uses'] = isset($normalized['uses_remaining']) ? intval($normalized['uses_remaining']) : 0;
    }
    if (!isset($normalized['uses_remaining'])) {
        $normalized['uses_remaining'] = isset($normalized['total_uses']) ? intval($normalized['total_uses']) : 0;
    } else {
        $normalized['uses_remaining'] = intval($normalized['uses_remaining']);
    }
    if (!isset($normalized['status']) || $normalized['status'] === '') {
        $normalized['status'] = 'active';
    }
    if (!isset($normalized['price'])) {
        $normalized['price'] = isset($normalized['revenue']) ? floatval($normalized['revenue']) : 0;
    } else {
        $normalized['price'] = floatval($normalized['price']);
    }
    if (!isset($normalized['created_at'])) {
        $normalized['created_at'] = date('c');
    }
    if (!isset($normalized['updated_at'])) {
        $normalized['updated_at'] = $normalized['created_at'];
    }
    if (!isset($normalized['expires_at']) && isset($normalized['duration_days'])) {
        $normalized['expires_at'] = date('c', time() + intval($normalized['duration_days']) * 86400);
    }
    if (!isset($normalized['usage_logs']) || !is_array($normalized['usage_logs'])) {
        $normalized['usage_logs'] = [];
    }
    
    return $normalized;
}

function mergeDatabases($serverDb, $incomingDb, $deletedKeys = []) {
    if (!is_array($deletedKeys)) $deletedKeys = [];
    
    $merged = $serverDb;
    
    // Index current server keys by code
    $serverKeys = [];
    foreach ($serverDb['keys'] ?? [] as $key) {
        if (!isset($key['key'])) continue;
        $serverKeys[$key['key']] = normalizeKeyEntry($key);
    }
    
    // Remove keys explicitly deleted by the client
    foreach ($deletedKeys as $delKey) {
        $delKey = trim((string)$delKey);
        if ($delKey !== '' && isset($serverKeys[$delKey])) {
            unset($serverKeys[$delKey]);
        }
    }
    
    // Merge incoming keys, keeping usage counters from whichever is lower
    foreach ($incomingDb['keys'] ?? [] as $key) {
        if (!isset($key['key'])) continue;
        
        $keyCode = $key['key'];
        $incomingKey = normalizeKeyEntry($key);
        
        if (isset($serverKeys[$keyCode])) {
            $serverKey = $serverKeys[$keyCode];
            $incomingKey['uses_remaining'] = min(
                $incomingKey['uses_remaining'],
                $serverKey['uses_remaining']
            );

            $serverUpdatedTs = isset($serverKey['updated_at']) ? strtotime($serverKey['updated_at']) : 0;
            $incomingUpdatedTs = isset($incomingKey['updated_at']) ? strtotime($incomingKey['updated_at']) : 0;
            if ($serverUpdatedTs > $incomingUpdatedTs) {
                $incomingKey['status'] = $serverKey['status'];
                $incomingKey['updated_at'] = $serverKey['updated_at'] ?? $incomingKey['updated_at'];
            }
            
            if (!isset($incomingKey['usage_logs']) || !is_array($incomingKey['usage_logs'])) {
                $incomingKey['usage_logs'] = [];
            }
            if (isset($serverKey['usage_logs']) && is_array($serverKey['usage_logs'])) {
                $incomingKey['usage_logs'] = array_merge($serverKey['usage_logs'], $incomingKey['usage_logs']);
            }
            
            if (empty($incomingKey['created_at']) && !empty($serverKey['created_at'])) {
                $incomingKey['created_at'] = $serverKey['created_at'];
            }
            if (empty($incomingKey['expires_at']) && !empty($serverKey['expires_at'])) {
                $incomingKey['expires_at'] = $serverKey['expires_at'];
            }
        }
        
        $serverKeys[$keyCode] = $incomingKey;
    }
    
    $merged['keys'] = array_values($serverKeys);
    
    // Merge settings/activity logs
    $merged['settings'] = array_merge($serverDb['settings'] ?? [], $incomingDb['settings'] ?? []);
    $merged['activity_logs'] = array_merge($serverDb['activity_logs'] ?? [], $incomingDb['activity_logs'] ?? []);
    if (count($merged['activity_logs']) > 100) {
        $merged['activity_logs'] = array_slice($merged['activity_logs'], -100);
    }
    
    // Keep latest revenue provided by client, otherwise preserve server copy
    if (isset($incomingDb['revenue']) && is_numeric($incomingDb['revenue'])) {
        $merged['revenue'] = floatval($incomingDb['revenue']);
    } elseif (!isset($merged['revenue'])) {
        $merged['revenue'] = 0;
    }
    
    // Normalize admin password to both locations
    if (isset($incomingDb['settings']['admin_password'])) {
        $merged['settings']['admin_password'] = $incomingDb['settings']['admin_password'];
        $merged['admin_password'] = $incomingDb['settings']['admin_password'];
    } elseif (isset($merged['settings']['admin_password'])) {
        $merged['admin_password'] = $merged['settings']['admin_password'];
    }
    
    return $merged;
}

// Handle the request
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

$db = loadDatabase();
$db = mergeDatabases($db, ['keys' => []]);

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    switch ($action) {
        case 'validate_key':
            $key = strtoupper(trim($input['key'] ?? ''));
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
            
            // Find the key
            $key_found = null;
            $key_index = null;
            
            foreach ($db['keys'] ?? [] as $index => $k) {
                if (!isset($k['key'])) continue;
                if (strtoupper($k['key']) === $key) {
                    $key_found = $k;
                    $key_index = $index;
                    break;
                }
            }
            
            if (!$key_found) {
                echo json_encode([
                    'valid' => false,
                    'message' => 'Key not found',
                    'status' => 'invalid'
                ]);
                exit;
            }
            
            // Check status
            if ($key_found['status'] !== 'active') {
                echo json_encode([
                    'valid' => false,
                    'message' => 'Key is ' . $key_found['status'],
                    'status' => $key_found['status']
                ]);
                exit;
            }
            
            // Check expiration
            $expires_at = strtotime($key_found['expires_at']);
            $current_time = time();
            
            if ($current_time > $expires_at) {
                $db['keys'][$key_index]['status'] = 'expired';
                $db['keys'][$key_index]['updated_at'] = date('c');
                saveDatabase($db);
                
                echo json_encode([
                    'valid' => false,
                    'message' => 'Key has expired',
                    'status' => 'expired'
                ]);
                exit;
            }
            
            // Check uses remaining
            if ($key_found['uses_remaining'] <= 0) {
                echo json_encode([
                    'valid' => false,
                    'message' => 'No uses remaining',
                    'status' => 'exhausted'
                ]);
                exit;
            }
            
            // Valid key - decrement uses
            $db['keys'][$key_index]['uses_remaining'] = max(0, $db['keys'][$key_index]['uses_remaining'] - 1);
            $db['keys'][$key_index]['updated_at'] = date('c');
            
            // Log usage
            $usage_log = [
                'used_at' => date('c'),
                'ip' => $ip,
                'user_agent' => $user_agent
            ];
            
            if (!isset($db['keys'][$key_index]['usage_logs'])) {
                $db['keys'][$key_index]['usage_logs'] = [];
            }
            $db['keys'][$key_index]['usage_logs'][] = $usage_log;
            
            // Log activity
            $db = logActivity($db, "Key used: {$key} (IP: {$ip})", 'info');
            
            saveDatabase($db);
            
            // Calculate days remaining
            $days_remaining = ceil(($expires_at - $current_time) / (60 * 60 * 24));
            
            echo json_encode([
                'valid' => true,
                'message' => 'Access granted',
                'status' => 'active',
                'key_data' => [
                    'key' => $key_found['key'],
                    'expires_at' => $key_found['expires_at'],
                    'days_remaining' => $days_remaining,
                    'uses_remaining' => $db['keys'][$key_index]['uses_remaining'],
                    'total_uses' => $key_found['total_uses'],
                    'duration_days' => $key_found['duration_days'],
                    'customer_name' => $key_found['customer_name'] ?? '',
                    'customer_email' => $key_found['customer_email'] ?? ''
                ]
            ]);
            break;
            
        case 'check_status':
            $key = strtoupper(trim($input['key'] ?? ''));
            
            $key_found = null;
            foreach ($db['keys'] ?? [] as $k) {
                if (!isset($k['key'])) continue;
                if (strtoupper($k['key']) === $key) {
                    $key_found = $k;
                    break;
                }
            }
            
            if ($key_found) {
                $expires_at = strtotime($key_found['expires_at']);
                $current_time = time();
                $days_remaining = ceil(($expires_at - $current_time) / (60 * 60 * 24));
                
                echo json_encode([
                    'found' => true,
                    'status' => $key_found['status'],
                    'expires_at' => $key_found['expires_at'],
                    'days_remaining' => $days_remaining,
                    'uses_remaining' => $key_found['uses_remaining'],
                    'total_uses' => $key_found['total_uses']
                ]);
            } else {
                echo json_encode(['found' => false]);
            }
            break;

        case 'save_admin_db':
            $incoming_db = $input['db'] ?? null;
            $password = $input['admin_password'] ?? '';
            $deleted_keys = $input['deleted_keys'] ?? [];

            if (!$incoming_db || !is_array($incoming_db)) {
                echo json_encode(['success' => false, 'message' => 'No database payload received']);
                exit;
            }

            $current_password = $db['settings']['admin_password'] ?? $db['admin_password'] ?? 'admin123';
            if ($current_password && $password !== $current_password) {
                echo json_encode(['success' => false, 'message' => 'Invalid admin password']);
                exit;
            }

            if (!isset($incoming_db['settings'])) {
                $incoming_db['settings'] = [];
            }
            if (!isset($incoming_db['settings']['admin_password']) && isset($incoming_db['admin_password'])) {
                $incoming_db['settings']['admin_password'] = $incoming_db['admin_password'];
            }
            $incoming_db['admin_password'] = $incoming_db['settings']['admin_password'] ?? $current_password;

            // Merge incoming data into server DB so keys from other devices are preserved
            $merged_db = mergeDatabases($db, $incoming_db, $deleted_keys);

            $saved = saveDatabase($merged_db);

            if (!$saved) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'message' => 'Failed to save database file. Check file permissions on the server.'
                ]);
                exit;
            }

            // Update in-memory copy for subsequent actions in this request
            $db = $merged_db;

            echo json_encode(['success' => true, 'message' => 'Database saved', 'db' => $merged_db]);
            break;
            
        default:
            echo json_encode(['error' => 'Invalid action']);
    }
} elseif ($method === 'GET') {
    switch ($action) {
        case 'get_stats':
            $keys = $db['keys'] ?? [];
            $total_keys = count($keys);
            $active_keys = count(array_filter($keys, function($k) {
                return isset($k['status']) && $k['status'] === 'active';
            }));
            $expired_keys = count(array_filter($keys, function($k) {
                return isset($k['status']) && $k['status'] === 'expired';
            }));
            
            $total_revenue = $db['revenue'] ?? 0;
            $total_uses = array_reduce($keys, function($sum, $k) {
                $total = isset($k['total_uses']) ? $k['total_uses'] : 0;
                $remaining = isset($k['uses_remaining']) ? $k['uses_remaining'] : 0;
                return $sum + ($total - $remaining);
            }, 0);
            
            echo json_encode([
                'total_keys' => $total_keys,
                'active_keys' => $active_keys,
                'expired_keys' => $expired_keys,
                'total_revenue' => $total_revenue,
                'total_uses' => $total_uses
            ]);
            break;
            
        case 'get_settings':
            echo json_encode([
                'redirect_url' => $db['settings']['redirect_url'] ?? 'https://your-site.com/purchase',
                'auto_expire' => $db['settings']['auto_expire'] ?? true,
                'enable_logging' => $db['settings']['enable_logging'] ?? true
            ]);
            break;

        case 'get_admin_db':
            echo json_encode(mergeDatabases($db, ['keys' => []]));
            break;
            
        default:
            echo json_encode(['error' => 'Invalid action']);
    }
}
?>
