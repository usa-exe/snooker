<?php
session_start();
require_once 'db.php';

$match_id = $_GET['match_id'] ?? 0;

// Get match details
$match_query = "SELECT m.*, t.tournament_name, t.tournament_type, 
                       p1.player_name as player1_name, p2.player_name as player2_name,
                       st.table_name, st.id as table_id
                FROM tournament_matches m
                JOIN tournaments t ON m.tournament_id = t.tournament_id
                LEFT JOIN tournament_players p1 ON m.player1_id = p1.tournament_player_id
                LEFT JOIN tournament_players p2 ON m.player2_id = p2.tournament_player_id
                LEFT JOIN snooker_tables st ON m.table_id = st.id
                WHERE m.match_id = $match_id";
$match_result = mysqli_query($conn, $match_query);
$match = mysqli_fetch_assoc($match_result);

// Get available tables
$tables_query = "SELECT id, table_name, status FROM snooker_tables WHERE status = 'Free' OR id = " . ($match['table_id'] ?? 0);
$tables_result = mysqli_query($conn, $tables_query);
$tables_data = [];
while($table = mysqli_fetch_assoc($tables_result)) {
    $tables_data[] = $table;
}

// Update score
if(isset($_POST['submit_score'])) {
    $player1_score = intval($_POST['player1_score']);
    $player2_score = intval($_POST['player2_score']);
    $table_id = $_POST['table_id'] ? intval($_POST['table_id']) : NULL;
    $match_date = mysqli_real_escape_string($conn, $_POST['match_date']);
    $start_time = mysqli_real_escape_string($conn, $_POST['start_time']);
    
    // Determine winner
    $winner_id = NULL;
    if($player1_score > $player2_score) {
        $winner_id = $match['player1_id'];
    } elseif($player2_score > $player1_score) {
        $winner_id = $match['player2_id'];
    }
    
    $update_query = "UPDATE tournament_matches SET 
                     player1_score = $player1_score,
                     player2_score = $player2_score,
                     table_id = " . ($table_id ? $table_id : 'NULL') . ",
                     match_date = " . ($match_date ? "'$match_date'" : 'NULL') . ",
                     start_time = " . ($start_time ? "'$start_time'" : 'NULL') . ",
                     match_status = 'Completed',
                     winner_id = " . ($winner_id ? $winner_id : 'NULL') . ",
                     end_time = NOW()
                     WHERE match_id = $match_id";
    
    if(mysqli_query($conn, $update_query)) {
        // Update player status if knockout
        if($match['tournament_type'] == 'Knockout' && $winner_id) {
            $loser_id = ($winner_id == $match['player1_id']) ? $match['player2_id'] : $match['player1_id'];
            $update_loser = "UPDATE tournament_players SET player_status = 'Eliminated' 
                            WHERE tournament_player_id = $loser_id";
            mysqli_query($conn, $update_loser);
        }
        
        // Update table status if assigned
        if($table_id) {
            $update_table = "UPDATE snooker_tables SET status = 'Occupied' WHERE id = $table_id";
            mysqli_query($conn, $update_table);
        }
        
        header("Location: tournament_details.php?id={$match['tournament_id']}&score_updated=1");
        exit();
    } else {
        $error = "Error updating score: " . mysqli_error($conn);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Enter Match Score | Snooker Tournament</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .score-input {
            font-size: 3rem;
            height: 80px;
            text-align: center;
            border: 3px solid #e5e7eb;
            transition: all 0.3s ease;
        }
        .score-input:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }
        .player-card {
            transition: all 0.3s ease;
            border: 2px solid transparent;
        }
        .player-card.active {
            border-color: #3b82f6;
            background-color: #eff6ff;
        }
        .table-status {
            font-size: 0.75rem;
            padding: 2px 8px;
            border-radius: 12px;
        }
        .table-status-free {
            background-color: #10b981;
            color: white;
        }
        .table-status-occupied {
            background-color: #ef4444;
            color: white;
        }
        .table-status-reserved {
            background-color: #f59e0b;
            color: white;
        }
        .winner-badge {
            animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }
        .vs-circle {
            width: 60px;
            height: 60px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            font-weight: bold;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        }
    </style>
</head>
<body class="bg-blue-100 font-sans">

  <!-- Sidebar -->
  <?php include 'layout/sidebar.php'; ?>

  <!-- Main Content Area -->
  <div class="min-h-screen lg:ml-64">
    
    <!-- Header -->
    <?php include "layout/header.php"; ?>

    <!-- Main Content -->
    <main class="pt-16 p-6">
      
      <!-- Page Content -->
      <div id="content-area" class="space-y-2 bg-blue-100 p-6 rounded-lg">
            <div class="max-w-6xl mx-auto">
                <?php if($match): ?>
                
                <!-- Page Header -->
                <div class="mb-6">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <h1 class="text-3xl font-bold text-gray-800">
                                <i class="fas fa-futbol text-blue-600 mr-2"></i>
                                Enter Match Score
                            </h1>
                            <div class="flex items-center space-x-4 mt-2 text-gray-600">
                                <span class="px-3 py-1 bg-blue-100 text-blue-800 rounded-full text-sm">
                                    <i class="fas fa-trophy mr-1"></i>
                                    <?php echo $match['tournament_name']; ?>
                                </span>
                                <span class="px-3 py-1 bg-green-100 text-green-800 rounded-full text-sm">
                                    <i class="fas fa-layer-group mr-1"></i>
                                    Round <?php echo $match['round_number']; ?>
                                </span>
                                <span class="px-3 py-1 bg-purple-100 text-purple-800 rounded-full text-sm">
                                    <i class="fas fa-hashtag mr-1"></i>
                                    Match <?php echo $match['match_order']; ?>
                                </span>
                            </div>
                        </div>
                        <a href="tournament_details.php?id=<?php echo $match['tournament_id']; ?>" 
                           class="px-4 py-2 bg-gray-600 text-white rounded-lg hover:bg-gray-700 transition-colors">
                            <i class="fas fa-arrow-left mr-2"></i>Back to Tournament
                        </a>
                    </div>
                </div>
                
                <?php if(isset($error)): ?>
                <div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 rounded mb-6">
                    <div class="flex">
                        <div class="flex-shrink-0">
                            <i class="fas fa-exclamation-circle"></i>
                        </div>
                        <div class="ml-3">
                            <p class="font-medium">Error</p>
                            <p><?php echo $error; ?></p>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    
                    <!-- Left Column: Match Info -->
                    <div class="lg:col-span-2 space-y-6">
                        
                        <!-- Match Card -->
                        <div class="bg-white rounded-xl shadow-lg p-6">
                            <div class="text-center mb-6">
                                <h2 class="text-2xl font-bold text-gray-800 mb-2">Match Details</h2>
                                <p class="text-gray-600">Fill in the match information below</p>
                            </div>
                            
                            <form method="POST" action="" class="space-y-6">
                                
                                <!-- Match Schedule -->
                                <div class="bg-gray-50 p-4 rounded-lg">
                                    <h3 class="text-lg font-semibold text-gray-800 mb-3">
                                        <i class="fas fa-calendar-alt text-blue-600 mr-2"></i>
                                        Schedule & Venue
                                    </h3>
                                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                                <i class="far fa-calendar mr-1"></i>Match Date
                                            </label>
                                            <input type="date" name="match_date" 
                                                   value="<?php echo date('Y-m-d'); ?>"
                                                   class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                        </div>
                                        
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                                <i class="far fa-clock mr-1"></i>Start Time
                                            </label>
                                            <input type="time" name="start_time" 
                                                   value="<?php echo date('H:i'); ?>"
                                                   class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                        </div>
                                        
                                        <div>
                                            <label class="block text-sm font-medium text-gray-700 mb-1">
                                                <i class="fas fa-table-tennis mr-1"></i>Table
                                            </label>
                                            <select name="table_id"
                                                    class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                                                <option value="">Select Table</option>
                                                <?php foreach($tables_data as $table): ?>
                                                <?php 
                                                    $status_class = 'table-status-' . strtolower($table['status']);
                                                    $status_text = $table['status'];
                                                ?>
                                                <option value="<?php echo $table['id']; ?>" 
                                                    <?php echo ($table['id'] == $match['table_id']) ? 'selected' : ''; ?>
                                                    class="flex justify-between">
                                                    <?php echo $table['table_name']; ?>
                                                    <span class="<?php echo $status_class; ?> table-status ml-2">
                                                        <?php echo $status_text; ?>
                                                    </span>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Scores Section -->
                                <div class="bg-gray-50 p-6 rounded-lg">
                                    <h3 class="text-lg font-semibold text-gray-800 mb-4">
                                        <i class="fas fa-bullseye text-blue-600 mr-2"></i>
                                        Enter Match Scores
                                    </h3>
                                    
                                    <div class="flex flex-col md:flex-row items-center justify-center gap-6">
                                        
                                        <!-- Player 1 -->
                                        <div class="player-card w-full md:w-2/5 bg-white p-6 rounded-xl shadow text-center" 
                                             id="player1_card">
                                            <div class="mb-4">
                                                <div class="text-xl font-bold text-gray-800 mb-1">
                                                    <?php echo $match['player1_name'] ?: 'Player 1'; ?>
                                                </div>
                                                <div class="text-sm text-gray-500">
                                                    Player 1
                                                </div>
                                            </div>
                                            
                                            <div class="relative">
                                                <input type="number" name="player1_score" 
                                                       id="player1_score"
                                                       min="0" max="100" 
                                                       value="<?php echo $match['player1_score'] ?: 0; ?>"
                                                       class="score-input w-full rounded-lg">
                                                <div class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400">
                                                    Points
                                                </div>
                                            </div>
                                            
                                            <div class="mt-4 flex justify-center space-x-2">
                                                <button type="button" onclick="adjustScore('player1_score', -1)" 
                                                        class="px-3 py-1 bg-red-100 text-red-600 rounded hover:bg-red-200">
                                                    <i class="fas fa-minus"></i>
                                                </button>
                                                <button type="button" onclick="adjustScore('player1_score', 1)" 
                                                        class="px-3 py-1 bg-green-100 text-green-600 rounded hover:bg-green-200">
                                                    <i class="fas fa-plus"></i>
                                                </button>
                                                <button type="button" onclick="setScore('player1_score', 0)" 
                                                        class="px-3 py-1 bg-gray-100 text-gray-600 rounded hover:bg-gray-200">
                                                    <i class="fas fa-redo"></i>
                                                </button>
                                            </div>
                                        </div>
                                        
                                        <!-- VS Circle -->
                                        <div class="my-4 md:my-0">
                                            <div class="vs-circle">
                                                VS
                                            </div>
                                        </div>
                                        
                                        <!-- Player 2 -->
                                        <div class="player-card w-full md:w-2/5 bg-white p-6 rounded-xl shadow text-center"
                                             id="player2_card">
                                            <div class="mb-4">
                                                <div class="text-xl font-bold text-gray-800 mb-1">
                                                    <?php echo $match['player2_name'] ?: 'Player 2'; ?>
                                                </div>
                                                <div class="text-sm text-gray-500">
                                                    Player 2
                                                </div>
                                            </div>
                                            
                                            <div class="relative">
                                                <input type="number" name="player2_score" 
                                                       id="player2_score"
                                                       min="0" max="100" 
                                                       value="<?php echo $match['player2_score'] ?: 0; ?>"
                                                       class="score-input w-full rounded-lg">
                                                <div class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400">
                                                    Points
                                                </div>
                                            </div>
                                            
                                            <div class="mt-4 flex justify-center space-x-2">
                                                <button type="button" onclick="adjustScore('player2_score', -1)" 
                                                        class="px-3 py-1 bg-red-100 text-red-600 rounded hover:bg-red-200">
                                                    <i class="fas fa-minus"></i>
                                                </button>
                                                <button type="button" onclick="adjustScore('player2_score', 1)" 
                                                        class="px-3 py-1 bg-green-100 text-green-600 rounded hover:bg-green-200">
                                                    <i class="fas fa-plus"></i>
                                                </button>
                                                <button type="button" onclick="setScore('player2_score', 0)" 
                                                        class="px-3 py-1 bg-gray-100 text-gray-600 rounded hover:bg-gray-200">
                                                    <i class="fas fa-redo"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <!-- Score Preview -->
                                    <div class="mt-6 text-center">
                                        <div class="text-sm text-gray-600 mb-2">Current Score</div>
                                        <div class="text-4xl font-bold text-gray-800" id="score_preview">
                                            <?php echo ($match['player1_score'] ?: 0) . ' - ' . ($match['player2_score'] ?: 0); ?>
                                        </div>
                                        <div class="text-sm text-gray-500 mt-2" id="winner_preview">
                                            <!-- Winner will be shown here -->
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Submit Section -->
                                <div class="flex flex-col sm:flex-row gap-4">
                                    <button type="submit" name="submit_score" 
                                            class="flex-1 bg-gradient-to-r from-green-500 to-emerald-600 text-white py-4 px-6 rounded-xl hover:from-green-600 hover:to-emerald-700 transition-all duration-300 text-lg font-bold shadow-lg">
                                        <i class="fas fa-check-circle mr-2"></i>
                                        Submit Match Score
                                    </button>
                                    
                                    <a href="tournament_details.php?id=<?php echo $match['tournament_id']; ?>" 
                                       class="flex-1 bg-gradient-to-r from-gray-500 to-gray-600 text-white py-4 px-6 rounded-xl hover:from-gray-600 hover:to-gray-700 transition-all duration-300 text-lg font-bold text-center shadow-lg">
                                        <i class="fas fa-times-circle mr-2"></i>
                                        Cancel
                                    </a>
                                </div>
                            </form>
                        </div>
                    </div>
                    
                    <!-- Right Column: Preview & Info -->
                    <div class="space-y-6">
                        
                        <!-- Match Preview Card -->
                        <div class="bg-white rounded-xl shadow-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4">
                                <i class="fas fa-eye text-purple-600 mr-2"></i>
                                Match Preview
                            </h3>
                            
                            <div class="text-center p-4 bg-gradient-to-r from-blue-50 to-indigo-50 rounded-lg">
                                <div class="text-xl font-bold text-gray-800 mb-2">
                                    <div id="preview_player1"><?php echo $match['player1_name'] ?: 'Player 1'; ?></div>
                                    <div class="my-2 text-gray-400">vs</div>
                                    <div id="preview_player2"><?php echo $match['player2_name'] ?: 'Player 2'; ?></div>
                                </div>
                                
                                <div class="mt-4">
                                    <div class="text-3xl font-bold text-gray-800 mb-2" id="live_score">
                                        0 - 0
                                    </div>
                                    <div class="text-sm text-gray-600" id="match_status">
                                        Match not started
                                    </div>
                                </div>
                                
                                <div class="mt-6">
                                    <div class="flex justify-center space-x-4">
                                        <div class="text-center">
                                            <div class="text-sm text-gray-600">Tournament</div>
                                            <div class="font-semibold text-gray-800"><?php echo $match['tournament_name']; ?></div>
                                        </div>
                                        <div class="text-center">
                                            <div class="text-sm text-gray-600">Round</div>
                                            <div class="font-semibold text-gray-800"><?php echo $match['round_number']; ?></div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Instructions Card -->
                        <div class="bg-white rounded-xl shadow-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4">
                                <i class="fas fa-info-circle text-blue-600 mr-2"></i>
                                Instructions
                            </h3>
                            <ul class="space-y-3 text-gray-600">
                                <li class="flex items-start">
                                    <i class="fas fa-check-circle text-green-500 mr-2 mt-1"></i>
                                    <span>Enter scores for both players</span>
                                </li>
                                <li class="flex items-start">
                                    <i class="fas fa-check-circle text-green-500 mr-2 mt-1"></i>
                                    <span>Select table and schedule</span>
                                </li>
                                <li class="flex items-start">
                                    <i class="fas fa-check-circle text-green-500 mr-2 mt-1"></i>
                                    <span>Winner will be determined automatically</span>
                                </li>
                                <li class="flex items-start">
                                    <i class="fas fa-check-circle text-green-500 mr-2 mt-1"></i>
                                    <span>Table status will be updated to 'Occupied'</span>
                                </li>
                                <li class="flex items-start">
                                    <i class="fas fa-check-circle text-green-500 mr-2 mt-1"></i>
                                    <span>Knockout: Loser will be marked as 'Eliminated'</span>
                                </li>
                            </ul>
                        </div>
                        
                        <!-- Quick Stats -->
                        <div class="bg-white rounded-xl shadow-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4">
                                <i class="fas fa-chart-bar text-orange-600 mr-2"></i>
                                Quick Stats
                            </h3>
                            <div class="grid grid-cols-2 gap-4">
                                <div class="bg-blue-50 p-3 rounded-lg text-center">
                                    <div class="text-2xl font-bold text-blue-600" id="total_points">0</div>
                                    <div class="text-sm text-gray-600">Total Points</div>
                                </div>
                                <div class="bg-green-50 p-3 rounded-lg text-center">
                                    <div class="text-2xl font-bold text-green-600" id="point_difference">0</div>
                                    <div class="text-sm text-gray-600">Point Difference</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <?php else: ?>
                <!-- Match Not Found -->
                <div class="bg-white rounded-xl shadow-lg p-8 text-center max-w-md mx-auto">
                    <div class="text-red-500 text-5xl mb-4">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>
                    <h2 class="text-2xl font-bold text-gray-800 mb-2">Match Not Found</h2>
                    <p class="text-gray-600 mb-6">The match you're looking for doesn't exist or has been removed.</p>
                    <a href="tournament_dashboard.php" 
                       class="inline-block px-6 py-3 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition-colors">
                        <i class="fas fa-arrow-left mr-2"></i>Back to Tournament Dashboard
                    </a>
                </div>
                <?php endif; ?>
            </div>
        </main>
    </div>
    
    <script>
        // Initialize time
        const now = new Date();
        const timeString = now.getHours().toString().padStart(2, '0') + ':' + 
                          now.getMinutes().toString().padStart(2, '0');
        document.querySelector('input[name="start_time"]').value = timeString;
        
        // Score adjustment functions
        function adjustScore(playerId, change) {
            const input = document.getElementById(playerId);
            let currentValue = parseInt(input.value) || 0;
            let newValue = currentValue + change;
            
            // Ensure value stays within bounds
            if (newValue < 0) newValue = 0;
            if (newValue > 100) newValue = 100;
            
            input.value = newValue;
            updateAll();
        }
        
        function setScore(playerId, value) {
            document.getElementById(playerId).value = value;
            updateAll();
        }
        
        function updateAll() {
            // Get scores
            const score1 = parseInt(document.getElementById('player1_score').value) || 0;
            const score2 = parseInt(document.getElementById('player2_score').value) || 0;
            
            // Update preview
            document.getElementById('score_preview').textContent = `${score1} - ${score2}`;
            document.getElementById('live_score').textContent = `${score1} - ${score2}`;
            
            // Update stats
            document.getElementById('total_points').textContent = score1 + score2;
            document.getElementById('point_difference').textContent = Math.abs(score1 - score2);
            
            // Determine winner and update UI
            const player1Card = document.getElementById('player1_card');
            const player2Card = document.getElementById('player2_card');
            const winnerPreview = document.getElementById('winner_preview');
            const matchStatus = document.getElementById('match_status');
            
            // Reset styles
            player1Card.classList.remove('active');
            player2Card.classList.remove('active');
            player1Card.style.borderColor = '';
            player2Card.style.borderColor = '';
            
            if (score1 > score2) {
                // Player 1 wins
                player1Card.classList.add('active');
                player1Card.style.borderColor = '#10b981';
                winnerPreview.innerHTML = `<span class="text-green-600 font-bold"><i class="fas fa-trophy mr-1"></i>${document.querySelector('#preview_player1').textContent} is winning!</span>`;
                matchStatus.innerHTML = `<span class="text-green-600"><i class="fas fa-check-circle mr-1"></i>Player 1 leading</span>`;
            } else if (score2 > score1) {
                // Player 2 wins
                player2Card.classList.add('active');
                player2Card.style.borderColor = '#10b981';
                winnerPreview.innerHTML = `<span class="text-green-600 font-bold"><i class="fas fa-trophy mr-1"></i>${document.querySelector('#preview_player2').textContent} is winning!</span>`;
                matchStatus.innerHTML = `<span class="text-green-600"><i class="fas fa-check-circle mr-1"></i>Player 2 leading</span>`;
            } else {
                // Draw
                winnerPreview.innerHTML = `<span class="text-yellow-600"><i class="fas fa-balance-scale mr-1"></i>Scores are tied!</span>`;
                matchStatus.innerHTML = `<span class="text-yellow-600"><i class="fas fa-equals mr-1"></i>Scores tied</span>`;
            }
            
            // Add pulsing animation for winner
            if (score1 !== score2) {
                const winnerCard = score1 > score2 ? player1Card : player2Card;
                winnerCard.classList.add('winner-badge');
            } else {
                player1Card.classList.remove('winner-badge');
                player2Card.classList.remove('winner-badge');
            }
        }
        
        // Add event listeners
        document.getElementById('player1_score').addEventListener('input', updateAll);
        document.getElementById('player2_score').addEventListener('input', updateAll);
        
        // Initialize
        updateAll();
        
        // Auto-focus on first score input
        document.getElementById('player1_score').focus();
        
        // Form validation
        document.querySelector('form').addEventListener('submit', function(e) {
            const score1 = parseInt(document.getElementById('player1_score').value) || 0;
            const score2 = parseInt(document.getElementById('player2_score').value) || 0;
            
            if (score1 === score2 && score1 > 0) {
                if (!confirm('Scores are equal! Are you sure you want to submit a draw?')) {
                    e.preventDefault();
                }
            }
            
            if (score1 === 0 && score2 === 0) {
                if (!confirm('Both scores are 0. Are you sure you want to submit?')) {
                    e.preventDefault();
                }
            }
        });
    </script>
</body>
</html>