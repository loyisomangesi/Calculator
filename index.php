<?php
session_start();

// Check if user is authenticated
$authenticated = isset($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW']);
$username = $authenticated ? $_SERVER['PHP_AUTH_USER'] : 'Guest';

// Handle logout - force re-authentication
if (isset($_POST['logout'])) {
    header('HTTP/1.1 401 Unauthorized');
    header('WWW-Authenticate: Basic realm="Advanced Calculator - Please Login"');
    session_destroy();
    echo '<!DOCTYPE html>
    <html>
    <head>
        <script>
            var xhr = new XMLHttpRequest();
            xhr.open("GET", window.location.href, true);
            xhr.setRequestHeader("Authorization", "Basic invalid");
            xhr.send();
            setTimeout(function() {
                window.location.reload(true);
            }, 100);
        </script>
    </head>
    <body>
        <p>Logging out...</p>
    </body>
    </html>';
    exit;
}

// Cookie preferences
$preferences = [];
if (isset($_COOKIE['calc_preferences'])) {
    $preferences = unserialize($_COOKIE['calc_preferences']);
} else {
    $preferences = [
        'theme' => 'light',
        'decimal_places' => 2,
        'recent_calculations' => [],
        'favourites' => []
    ];
}

// Save preferences cookie
function savePreferences($preferences) {
    setcookie('calc_preferences', serialize($preferences), time() + 86400 * 30, '/');
}

// File to store calculation history
$history_file = 'calc_history.txt';

// Load history
$history = [];
if (file_exists($history_file)) {
    $content = file_get_contents($history_file);
    if ($content) {
        $history = unserialize($content);
        if (!is_array($history)) $history = [];
    }
}

// Safe evaluation function
function calculate($expression) {
    $expression = str_replace([';', 'exec', 'system', 'shell_exec', 'passthru', 'eval'], '', $expression);
    
    if (!preg_match('/^[0-9+\-*\/.()^√% ]+$/', $expression)) {
        return null;
    }
    
    $expression = preg_replace('/√(\d+)/', 'sqrt($1)', $expression);
    $expression = preg_replace('/√\(([^)]+)\)/', 'sqrt($1)', $expression);
    $expression = preg_replace('/(\d+)%/', '($1/100)', $expression);
    $expression = preg_replace('/(\d+)\^(\d+)/', 'pow($1,$2)', $expression);
    
    try {
        $result = @eval('return ' . $expression . ';');
        return $result;
    } catch (Exception $e) {
        return null;
    }
}

// Format result based on preferences
function formatResult($result, $decimal_places) {
    if (is_numeric($result)) {
        return number_format($result, $decimal_places);
    }
    return $result;
}

// Handle form submissions
$result = '';
$error = '';
$message = '';
$current_expression = '';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Handle calculation
    if (isset($_POST['calculate'])) {
        $current_expression = trim($_POST['expression']);
        if (!empty($current_expression)) {
            $calculated = calculate($current_expression);
            
            if ($calculated !== null && $calculated !== false) {
                $formatted_result = formatResult($calculated, $preferences['decimal_places']);
                $result = $formatted_result;
                
                if ($authenticated && $username != 'Guest') {
                    $history[] = [
                        'user' => $username,
                        'expression' => $current_expression,
                        'result' => $formatted_result,
                        'raw_result' => $calculated,
                        'date' => date('Y-m-d H:i:s'),
                        'type' => 'standard'
                    ];
                    
                    if (count($history) > 100) {
                        $history = array_slice($history, -100);
                    }
                    
                    file_put_contents($history_file, serialize($history));
                    
                    $preferences['recent_calculations'][] = [
                        'expression' => $current_expression,
                        'result' => $formatted_result
                    ];
                    if (count($preferences['recent_calculations']) > 10) {
                        $preferences['recent_calculations'] = array_slice($preferences['recent_calculations'], -10);
                    }
                    savePreferences($preferences);
                }
            } else {
                $error = "Invalid expression! Please check your input.";
            }
        } else {
            $error = "Please enter an expression to calculate.";
        }
    }
    
    // Handle delete from history
    if (isset($_POST['delete']) && $authenticated) {
        $index = $_POST['delete'];
        if (isset($history[$index])) {
            unset($history[$index]);
            $history = array_values($history);
            file_put_contents($history_file, serialize($history));
            $message = "Entry deleted successfully!";
        }
    }
    
    // Handle edit (load into calculator)
    if (isset($_POST['edit']) && $authenticated) {
        $index = $_POST['edit'];
        if (isset($history[$index])) {
            $current_expression = $history[$index]['expression'];
            $result = $history[$index]['result'];
        }
    }
    
    // Handle update (save edited calculation)
    if (isset($_POST['update']) && $authenticated) {
        $index = $_POST['update'];
        $new_expression = $_POST['edited_expression'];
        $new_calculated = calculate($new_expression);
        
        if ($new_calculated !== null && $new_calculated !== false) {
            $new_result = formatResult($new_calculated, $preferences['decimal_places']);
            $history[$index]['expression'] = $new_expression;
            $history[$index]['result'] = $new_result;
            $history[$index]['raw_result'] = $new_calculated;
            $history[$index]['date'] = date('Y-m-d H:i:s');
            file_put_contents($history_file, serialize($history));
            $result = $new_result;
            $message = "Calculation updated successfully!";
        } else {
            $error = "Invalid expression for update!";
        }
    }
    
    // Handle add to favourites
    if (isset($_POST['add_favourite']) && $authenticated) {
        $expression = $_POST['fav_expression'];
        $result_val = $_POST['fav_result'];
        
        $exists = false;
        foreach ($preferences['favourites'] as $fav) {
            if ($fav['expression'] == $expression) {
                $exists = true;
                break;
            }
        }
        
        if (!$exists) {
            $preferences['favourites'][] = [
                'expression' => $expression,
                'result' => $result_val,
                'added' => date('Y-m-d')
            ];
            
            if (count($preferences['favourites']) > 20) {
                $preferences['favourites'] = array_slice($preferences['favourites'], -20);
            }
            
            savePreferences($preferences);
            $message = "Added to favourites!";
        } else {
            $message = "Already in favourites!";
        }
    }
    
    // Handle remove from favourites
    if (isset($_POST['remove_favourite'])) {
        $fav_index = $_POST['fav_index'];
        if (isset($preferences['favourites'][$fav_index])) {
            array_splice($preferences['favourites'], $fav_index, 1);
            savePreferences($preferences);
            $message = "Removed from favourites!";
        }
    }
    
    // Handle theme change
    if (isset($_POST['theme'])) {
        $preferences['theme'] = $_POST['theme'];
        savePreferences($preferences);
        // Refresh page to apply theme
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    
    // Handle decimal places change
    if (isset($_POST['decimal_places'])) {
        $preferences['decimal_places'] = (int)$_POST['decimal_places'];
        savePreferences($preferences);
        header("Location: " . $_SERVER['PHP_SELF']);
        exit;
    }
    
    // Handle clear history
    if (isset($_POST['clear_history']) && $authenticated) {
        $history = [];
        file_put_contents($history_file, serialize($history));
        $message = "History cleared!";
    }
}

// Get search and filter parameters from GET (not POST)
$search_term = isset($_GET['search']) ? trim($_GET['search']) : '';
$date_filter = isset($_GET['date_filter']) ? trim($_GET['date_filter']) : '';

// Apply search and filter to history
$filtered_history = $history;

// Search by keyword (expression or result)
if (!empty($search_term)) {
    $filtered_history = array_filter($history, function($item) use ($search_term) {
        return stripos($item['expression'], $search_term) !== false ||
               stripos($item['result'], $search_term) !== false;
    });
    // Reset keys after filtering
    $filtered_history = array_values($filtered_history);
}

// Filter by date
if (!empty($date_filter)) {
    $filtered_history = array_filter($filtered_history, function($item) use ($date_filter) {
        $item_date = substr($item['date'], 0, 10);
        return $item_date == $date_filter;
    });
    $filtered_history = array_values($filtered_history);
}

$theme = $preferences['theme'];
$decimal_places = $preferences['decimal_places'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Advanced Calculator | Smart Math Tool</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: <?php echo $theme == 'dark' ? '#1a1a2e' : 'linear-gradient(135deg, #667eea 0%, #764ba2 100%)'; ?>;
            min-height: 100vh;
            padding: 20px;
            transition: all 0.3s;
        }
        
        .container {
            max-width: 1300px;
            margin: 0 auto;
        }
        
        .header {
            background: <?php echo $theme == 'dark' ? '#16213e' : 'white'; ?>;
            border-radius: 20px;
            padding: 20px 30px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        }
        
        .user-info {
            display: flex;
            align-items: center;
            gap: 15px;
        }
        
        .avatar {
            width: 50px;
            height: 50px;
            background: linear-gradient(135deg, #667eea, #764ba2);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            color: white;
        }
        
        .user-details h3 {
            color: <?php echo $theme == 'dark' ? '#eee' : '#333'; ?>;
        }
        
        .user-details p {
            color: #666;
            font-size: 12px;
        }
        
        .settings {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }
        
        .settings select {
            padding: 8px 12px;
            border-radius: 8px;
            border: 1px solid #ddd;
            background: <?php echo $theme == 'dark' ? '#0f3460' : 'white'; ?>;
            color: <?php echo $theme == 'dark' ? '#eee' : '#333'; ?>;
        }
        
        .logout-btn {
            background: #dc3545;
            color: white;
            padding: 8px 16px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            transition: all 0.3s;
        }
        
        .logout-btn:hover {
            background: #c82333;
            transform: translateY(-2px);
        }
        
        .calculator-card {
            background: <?php echo $theme == 'dark' ? '#16213e' : 'white'; ?>;
            border-radius: 20px;
            padding: 30px;
            margin-bottom: 30px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
        }
        
        .display {
            margin-bottom: 20px;
        }
        
        .display input {
            width: 100%;
            padding: 20px;
            font-size: 1.8em;
            text-align: right;
            border: 2px solid <?php echo $theme == 'dark' ? '#e94560' : '#667eea'; ?>;
            border-radius: 15px;
            background: <?php echo $theme == 'dark' ? '#1a1a2e' : '#f8f9fa'; ?>;
            color: <?php echo $theme == 'dark' ? '#eee' : '#333'; ?>;
            font-family: monospace;
        }
        
        .result-area {
            margin-top: 10px;
            padding: 15px;
            background: <?php echo $theme == 'dark' ? '#0f3460' : '#e9ecef'; ?>;
            border-radius: 15px;
            text-align: right;
        }
        
        .result-label {
            font-size: 12px;
            color: #666;
        }
        
        .result-value {
            font-size: 2em;
            font-weight: bold;
            color: #28a745;
            word-break: break-all;
        }
        
        .error-message {
            color: #dc3545;
            padding: 10px;
            background: #f8d7da;
            border-radius: 10px;
            margin-top: 10px;
        }
        
        .success-message {
            color: #155724;
            padding: 10px;
            background: #d4edda;
            border-radius: 10px;
            margin-top: 10px;
        }
        
        .buttons {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 12px;
            margin-top: 20px;
        }
        
        .calc-btn {
            padding: 18px;
            font-size: 1.2em;
            font-weight: 600;
            border: none;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.2s;
            background: <?php echo $theme == 'dark' ? '#0f3460' : '#f8f9fa'; ?>;
            color: <?php echo $theme == 'dark' ? '#eee' : '#333'; ?>;
        }
        
        .calc-btn:hover {
            transform: translateY(-2px);
            filter: brightness(0.95);
        }
        
        .calc-btn.operator {
            background: <?php echo $theme == 'dark' ? '#e94560' : '#764ba2'; ?>;
            color: white;
        }
        
        .calc-btn.equals {
            background: #28a745;
            color: white;
            grid-column: span 2;
        }
        
        .calc-btn.clear {
            background: #dc3545;
            color: white;
        }
        
        .calc-btn.function {
            background: <?php echo $theme == 'dark' ? '#1e3c72' : '#667eea'; ?>;
            color: white;
        }
        
        .favourites-section {
            background: <?php echo $theme == 'dark' ? '#16213e' : '#f8f9fa'; ?>;
            border-radius: 20px;
            padding: 20px;
            margin-bottom: 20px;
        }
        
        .favourites-grid {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 15px;
        }
        
        .fav-item {
            background: linear-gradient(135deg, #667eea, #764ba2);
            color: white;
            padding: 10px 15px;
            border-radius: 25px;
            cursor: pointer;
            transition: all 0.3s;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        
        .fav-item:hover {
            transform: scale(1.05);
        }
        
        .fav-remove {
            background: rgba(255,255,255,0.3);
            border: none;
            color: white;
            cursor: pointer;
            padding: 2px 6px;
            border-radius: 50%;
            font-size: 12px;
        }
        
        .history-section {
            background: <?php echo $theme == 'dark' ? '#16213e' : 'white'; ?>;
            border-radius: 20px;
            padding: 20px;
        }
        
        .history-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 20px;
        }
        
        .search-bar {
            display: flex;
            gap: 10px;
            flex: 1;
            flex-wrap: wrap;
        }
        
        .search-bar input, .search-bar select {
            padding: 10px;
            border-radius: 8px;
            border: 1px solid #ddd;
        }
        
        .search-bar input {
            flex: 2;
            min-width: 150px;
        }
        
        .search-bar select {
            flex: 1;
            min-width: 120px;
        }
        
        .search-bar button {
            padding: 10px 20px;
            background: #28a745;
            color: white;
            border: none;
            border-radius: 8px;
            cursor: pointer;
        }
        
        .search-bar button.reset {
            background: #6c757d;
        }
        
        .history-table {
            width: 100%;
            border-collapse: collapse;
            overflow-x: auto;
            display: block;
        }
        
        .history-table th, .history-table td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid <?php echo $theme == 'dark' ? '#0f3460' : '#e0e0e0'; ?>;
        }
        
        .history-table th {
            background: <?php echo $theme == 'dark' ? '#0f3460' : '#667eea'; ?>;
            color: white;
        }
        
        .action-buttons {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
        }
        
        .action-btn {
            padding: 5px 10px;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 12px;
        }
        
        .action-btn.edit {
            background: #ffc107;
        }
        
        .action-btn.delete {
            background: #dc3545;
            color: white;
        }
        
        .action-btn.fav {
            background: #28a745;
            color: white;
        }
        
        .update-form {
            display: flex;
            gap: 10px;
            align-items: center;
        }
        
        .update-form input {
            padding: 5px 10px;
            border-radius: 5px;
            border: 1px solid #ddd;
            flex: 1;
        }
        
        .filter-info {
            background: <?php echo $theme == 'dark' ? '#0f3460' : '#e9ecef'; ?>;
            padding: 10px;
            border-radius: 8px;
            margin-bottom: 15px;
            font-size: 14px;
        }
        
        @media (max-width: 768px) {
            .buttons {
                grid-template-columns: repeat(4, 1fr);
                gap: 8px;
            }
            
            .calc-btn {
                padding: 12px;
                font-size: 1em;
            }
            
            .history-table {
                font-size: 12px;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <!-- Header with User Info -->
        <div class="header">
            <div class="user-info">
                <div class="avatar">
                    <?php echo $authenticated ? '👤' : '🔒'; ?>
                </div>
                <div class="user-details">
                    <h3><?php echo htmlspecialchars($username); ?></h3>
                    <p><?php echo $authenticated ? '✅ Logged in - History saved' : '🔐 Login to save calculations and use favourites'; ?></p>
                </div>
            </div>
            <div class="settings">
                <form method="POST" style="display: inline;">
                    <select name="theme" onchange="this.form.submit()">
                        <option value="light" <?php echo $theme == 'light' ? 'selected' : ''; ?>>☀️ Light</option>
                        <option value="dark" <?php echo $theme == 'dark' ? 'selected' : ''; ?>>🌙 Dark</option>
                    </select>
                </form>
                <form method="POST" style="display: inline;">
                    <select name="decimal_places" onchange="this.form.submit()">
                        <option value="0" <?php echo $decimal_places == 0 ? 'selected' : ''; ?>>0 decimals</option>
                        <option value="1" <?php echo $decimal_places == 1 ? 'selected' : ''; ?>>1 decimal</option>
                        <option value="2" <?php echo $decimal_places == 2 ? 'selected' : ''; ?>>2 decimals</option>
                        <option value="3" <?php echo $decimal_places == 3 ? 'selected' : ''; ?>>3 decimals</option>
                        <option value="4" <?php echo $decimal_places == 4 ? 'selected' : ''; ?>>4 decimals</option>
                    </select>
                </form>
                <?php if ($authenticated): ?>
                    <form method="POST" style="display: inline;">
                        <button type="submit" name="logout" class="logout-btn" onclick="return confirm('Logout? You will need to login again.')">🚪 Logout</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- Calculator -->
        <div class="calculator-card">
            <form method="POST" id="calcForm">
                <div class="display">
                    <input type="text" name="expression" id="expression" value="<?php echo htmlspecialchars($current_expression); ?>" placeholder="Enter expression...">
                </div>
                
                <div class="result-area">
                    <div class="result-label">= Result</div>
                    <div class="result-value" id="resultDisplay">
                        <?php echo $result ?: '—'; ?>
                    </div>
                </div>
                
                <?php if ($error): ?>
                    <div class="error-message"><?php echo $error; ?></div>
                <?php endif; ?>
                
                <?php if (isset($message)): ?>
                    <div class="success-message"><?php echo $message; ?></div>
                <?php endif; ?>
                
                <div class="buttons">
                    <button type="button" class="calc-btn function" onclick="appendToExpression('7')">7</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('8')">8</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('9')">9</button>
                    <button type="button" class="calc-btn operator" onclick="appendToExpression('/')">÷</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('√')">√</button>
                    
                    <button type="button" class="calc-btn function" onclick="appendToExpression('4')">4</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('5')">5</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('6')">6</button>
                    <button type="button" class="calc-btn operator" onclick="appendToExpression('*')">×</button>
                    <button type="button" class="calc-btn operator" onclick="appendToExpression('^')">^</button>
                    
                    <button type="button" class="calc-btn function" onclick="appendToExpression('1')">1</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('2')">2</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('3')">3</button>
                    <button type="button" class="calc-btn operator" onclick="appendToExpression('-')">-</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('%')">%</button>
                    
                    <button type="button" class="calc-btn function" onclick="appendToExpression('0')">0</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('.')">.</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression('(')">(</button>
                    <button type="button" class="calc-btn operator" onclick="appendToExpression('+')">+</button>
                    <button type="button" class="calc-btn function" onclick="appendToExpression(')')">)</button>
                    
                    <button type="button" class="calc-btn clear" onclick="clearExpression()">C</button>
                    <button type="button" class="calc-btn equals" onclick="calculateExpression()">=</button>
                </div>
                
                <input type="hidden" name="calculate" id="calculate" value="1">
            </form>
            
            <?php if ($authenticated && !empty($preferences['favourites'])): ?>
                <div class="favourites-section" style="margin-top: 20px;">
                    <h3>⭐ My Favourites</h3>
                    <div class="favourites-grid">
                        <?php foreach ($preferences['favourites'] as $index => $fav): ?>
                            <div class="fav-item" onclick="useFavourite('<?php echo addslashes($fav['expression']); ?>')">
                                <?php echo htmlspecialchars($fav['expression']); ?> = <?php echo $fav['result']; ?>
                                <form method="POST" style="display: inline;" onclick="event.stopPropagation()">
                                    <input type="hidden" name="remove_favourite" value="1">
                                    <input type="hidden" name="fav_index" value="<?php echo $index; ?>">
                                    <button type="submit" class="fav-remove">✖</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        
        <!-- History Section -->
        <div class="history-section">
            <div class="history-header">
                <h3>📜 Calculation History</h3>
            </div>
            
            <!-- Search and Filter Form - Uses GET method -->
            <div class="search-bar">
                <form method="GET" style="display: flex; gap: 10px; width: 100%; flex-wrap: wrap;">
                    <input type="text" name="search" placeholder="Search by expression or result..." value="<?php echo htmlspecialchars($search_term); ?>">
                    <input type="date" name="date_filter" value="<?php echo htmlspecialchars($date_filter); ?>">
                    <button type="submit">🔍 Search</button>
                    <a href="<?php echo $_SERVER['PHP_SELF']; ?>" class="action-btn reset" style="background: #6c757d; color: white; padding: 10px 20px; text-decoration: none; border-radius: 8px;">🔄 Reset</a>
                </form>
            </div>
            
            <?php if (!empty($search_term) || !empty($date_filter)): ?>
                <div class="filter-info">
                    📌 Showing filtered results 
                    <?php if (!empty($search_term)): ?> - Search: "<?php echo htmlspecialchars($search_term); ?>"<?php endif; ?>
                    <?php if (!empty($date_filter)): ?> - Date: <?php echo $date_filter; ?><?php endif; ?>
                    (<?php echo count($filtered_history); ?> results)
                </div>
            <?php endif; ?>
            
            <?php if (!$authenticated): ?>
                <p style="text-align: center; padding: 40px;">🔐 Please log in to view your calculation history.</p>
            <?php elseif (count($filtered_history) > 0): ?>
                <div style="overflow-x: auto;">
                    <table class="history-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Expression</th>
                                <th>Result</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($filtered_history as $index => $entry): ?>
                                <tr>
                                    <td><?php echo $entry['date']; ?></td>
                                    <td><code><?php echo htmlspecialchars($entry['expression']); ?></code></td>
                                    <td><strong><?php echo $entry['result']; ?></strong></td>
                                    <td class="action-buttons">
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="edit" value="<?php echo $index; ?>">
                                            <button type="submit" class="action-btn edit">✏️ Edit</button>
                                        </form>
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="delete" value="<?php echo $index; ?>">
                                            <button type="submit" class="action-btn delete" onclick="return confirm('Delete this calculation?')">🗑️</button>
                                        </form>
                                        <form method="POST" style="display: inline;">
                                            <input type="hidden" name="add_favourite" value="1">
                                            <input type="hidden" name="fav_expression" value="<?php echo htmlspecialchars($entry['expression']); ?>">
                                            <input type="hidden" name="fav_result" value="<?php echo $entry['result']; ?>">
                                            <button type="submit" class="action-btn fav">⭐</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php if (isset($_POST['update']) && $_POST['update'] == $index): ?>
                                <tr>
                                    <td colspan="4">
                                        <form method="POST" class="update-form">
                                            <input type="hidden" name="update" value="<?php echo $index; ?>">
                                            <input type="text" name="edited_expression" value="<?php echo htmlspecialchars($entry['expression']); ?>" style="flex: 1; padding: 8px;">
                                            <button type="submit" class="action-btn edit">💾 Save Update</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <?php if ($authenticated): ?>
                    <form method="POST" style="margin-top: 20px; text-align: center;">
                        <button type="submit" name="clear_history" class="action-btn delete" onclick="return confirm('Clear ALL calculation history? This cannot be undone.')" style="padding: 10px 20px;">🗑️ Clear All History</button>
                    </form>
                <?php endif; ?>
                
            <?php else: ?>
                <p style="text-align: center; padding: 40px;">
                    <?php if (!empty($search_term) || !empty($date_filter)): ?>
                        🔍 No results found for your search. Try a different keyword or date.
                    <?php else: ?>
                        📝 No calculations yet. Start calculating!
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
    </div>
    
    <script>
        function appendToExpression(value) {
            const input = document.getElementById('expression');
            input.value += value;
            input.focus();
        }
        
        function clearExpression() {
            document.getElementById('expression').value = '';
            document.getElementById('resultDisplay').innerHTML = '—';
            document.getElementById('expression').focus();
        }
        
        function calculateExpression() {
            document.getElementById('calculate').value = '1';
            document.getElementById('calcForm').submit();
        }
        
        function useFavourite(expression) {
            document.getElementById('expression').value = expression;
            calculateExpression();
        }
        
        // Keyboard support
        document.addEventListener('keydown', function(e) {
            const key = e.key;
            const input = document.getElementById('expression');
            
            if (key >= '0' && key <= '9' || key === '.' || key === '+' || key === '-' || key === '*' || key === '/' || key === '(' || key === ')' || key === '%') {
                e.preventDefault();
                appendToExpression(key);
            } else if (key === 'Enter') {
                e.preventDefault();
                calculateExpression();
            } else if (key === 'Escape') {
                e.preventDefault();
                clearExpression();
            } else if (key === 'Backspace') {
                e.preventDefault();
                input.value = input.value.slice(0, -1);
            }
        });
    </script>
</body>
</html>