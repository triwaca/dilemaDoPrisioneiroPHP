<?php
session_start();

$dataFile = 'game_data.json';

// Função auxiliar para ler dados com segurança
function readData() {
    global $dataFile;
    if (!file_exists($dataFile)) {
        return ['players' => [], 'matches' => []];
    }
    $fp = fopen($dataFile, 'r');
    flock($fp, LOCK_SH);
    $json = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return json_decode($json, true) ?: ['players' => [], 'matches' => []];
}

// Função auxiliar para escrever dados com segurança
function writeData($data) {
    global $dataFile;
    $fp = fopen($dataFile, 'c');
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($data, JSON_PRETTY_PRINT));
    flock($fp, LOCK_UN);
    fclose($fp);
}

if (isset($_GET['action'])) {
    header('Content-Type: application/json');
    $action = $_GET['action'];
    $data = readData();
    $time = time();
    
    // Limpar jogadores inativos (mais de 15 segundos sem ping)
    foreach ($data['players'] as $id => $p) {
        if ($time - $p['last_active'] > 15) {
            unset($data['players'][$id]);
        }
    }
    
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $player_id = isset($_GET['player_id']) ? $_GET['player_id'] : (isset($input['player_id']) ? $input['player_id'] : null);

    if ($player_id && isset($data['players'][$player_id])) {
        $data['players'][$player_id]['last_active'] = $time;
    }

    if ($action === 'register') {
        $name = trim($input['name'] ?? 'Aluno');
        $newId = uniqid('p_');
        $data['players'][$newId] = [
            'name' => $name,
            'status' => 'lobby',
            'last_active' => $time
        ];
        writeData($data);
        echo json_encode(['success' => true, 'player_id' => $newId]);
        exit;
    }
    
    if ($action === 'poll_lobby') {
        $lobbyCount = 0;
        foreach ($data['players'] as $p) {
            if ($p['status'] === 'lobby' || $p['status'] === 'searching') {
                $lobbyCount++;
            }
        }
        writeData($data);
        echo json_encode(['success' => true, 'count' => $lobbyCount]);
        exit;
    }

    if ($action === 'find_match' && $player_id) {
        $data['players'][$player_id]['status'] = 'searching';
        
        // Procurar oponente
        $opponent_id = null;
        foreach ($data['players'] as $id => $p) {
            if ($id !== $player_id && $p['status'] === 'searching') {
                $opponent_id = $id;
                break;
            }
        }
        
        if ($opponent_id) {
            // Criar partida
            $matchId = uniqid('m_');
            $data['matches'][$matchId] = [
                'p1' => $player_id,
                'p2' => $opponent_id,
                'round' => 1,
                'p1_score' => 0,
                'p2_score' => 0,
                'p1_choice' => null,
                'p2_choice' => null,
                'history' => [] // Guarda as rodadas passadas
            ];
            $data['players'][$player_id]['status'] = 'playing';
            $data['players'][$opponent_id]['status'] = 'playing';
            $data['players'][$player_id]['match_id'] = $matchId;
            $data['players'][$opponent_id]['match_id'] = $matchId;
            
            writeData($data);
            echo json_encode(['success' => true, 'match_found' => true, 'match_id' => $matchId]);
            exit;
        }
        
        writeData($data);
        echo json_encode(['success' => true, 'match_found' => false]);
        exit;
    }

    // Verifica se já encontrou partida enquanto estava procurando passivamente
    if ($action === 'poll_match' && $player_id) {
        if ($data['players'][$player_id]['status'] === 'playing') {
            echo json_encode(['success' => true, 'match_found' => true, 'match_id' => $data['players'][$player_id]['match_id']]);
        } else {
            echo json_encode(['success' => true, 'match_found' => false]);
        }
        exit;
    }

    if ($action === 'play_turn' && $player_id) {
        $matchId = $data['players'][$player_id]['match_id'] ?? null;
        if (!$matchId || !isset($data['matches'][$matchId])) {
            echo json_encode(['success' => false, 'error' => 'Partida não encontrada']); exit;
        }
        
        $match = &$data['matches'][$matchId];
        $choice = $input['choice']; // 'cooperate' ou 'defect'
        
        $isP1 = ($match['p1'] === $player_id);
        if ($isP1) $match['p1_choice'] = $choice;
        else $match['p2_choice'] = $choice;
        
        // Se ambos jogaram, resolve a rodada
        if ($match['p1_choice'] !== null && $match['p2_choice'] !== null) {
            $c1 = $match['p1_choice'];
            $c2 = $match['p2_choice'];
            $pts1 = 0; $pts2 = 0;
            
            // Regras: CC=2/2, CD=0/3, DC=3/0, DD=0/0
            if ($c1 == 'cooperate' && $c2 == 'cooperate') { $pts1 = 2; $pts2 = 2; }
            elseif ($c1 == 'cooperate' && $c2 == 'defect') { $pts1 = 0; $pts2 = 3; }
            elseif ($c1 == 'defect' && $c2 == 'cooperate') { $pts1 = 3; $pts2 = 0; }
            elseif ($c1 == 'defect' && $c2 == 'defect') { $pts1 = 0; $pts2 = 0; }
            
            $match['p1_score'] += $pts1;
            $match['p2_score'] += $pts2;
            
            // Salva histórico da rodada
            $match['history'][] = [
                'round' => $match['round'],
                'p1_choice' => $c1, 'p2_choice' => $c2,
                'p1_pts' => $pts1, 'p2_pts' => $pts2
            ];
            
            $match['p1_choice'] = null;
            $match['p2_choice'] = null;
            $match['round']++;
        }
        
        writeData($data);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'get_match_state' && $player_id) {
        $matchId = $_GET['match_id'] ?? null;
        if (!isset($data['matches'][$matchId])) {
            echo json_encode(['success' => false]); exit;
        }
        
        $match = $data['matches'][$matchId];
        $isP1 = ($match['p1'] === $player_id);
        $op_id = $isP1 ? $match['p2'] : $match['p1'];
        
        $my_score = $isP1 ? $match['p1_score'] : $match['p2_score'];
        $op_score = $isP1 ? $match['p2_score'] : $match['p1_score'];
        $my_choice = $isP1 ? $match['p1_choice'] : $match['p2_choice'];
        $op_choice = $isP1 ? $match['p2_choice'] : $match['p1_choice'];
        
        // Gerar mensagem de resultado embutida da rodada anterior
        $last_round_msg = "";
        $history_count = count($match['history']);
        if ($history_count > 0 && $my_choice === null && $op_choice === null) {
            $last = $match['history'][$history_count - 1];
            $my_last_c = $isP1 ? $last['p1_choice'] : $last['p2_choice'];
            $op_last_c = $isP1 ? $last['p2_choice'] : $last['p1_choice'];
            $my_last_pts = $isP1 ? $last['p1_pts'] : $last['p2_pts'];
            
            $action_me = $my_last_c == 'cooperate' ? "cooperou" : "traiu";
            $action_op = $op_last_c == 'cooperate' ? "cooperou" : "traiu";
            
            $last_round_msg = "Rodada " . $last['round'] . ": Você $action_me e o Oponente $action_op. (+$my_last_pts pts)";
        }
        
        $response = [
            'success' => true,
            'round' => $match['round'],
            'my_score' => $my_score,
            'op_score' => $op_score,
            'opponent_name' => $data['players'][$op_id]['name'] ?? 'Oponente',
            'waiting_for_opponent' => ($my_choice !== null && $op_choice === null),
            'game_over' => ($match['round'] > 10),
            'last_round_msg' => $last_round_msg
        ];
        
        echo json_encode($response);
        exit;
    }
    
    echo json_encode(['success' => false, 'error' => 'Ação inválida']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>O Dilema do Prisioneiro</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f3f4f6; }
        .view { display: none; }
        .view.active { display: flex; animation: fadeIn 0.4s ease-out forwards; }
        .card { background: white; border-radius: 1rem; box-shadow: 0 10px 25px rgba(0,0,0,0.05); padding: 2rem; width: 100%; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        .btn { transition: all 0.2s; }
        .btn:active:not(:disabled) { transform: scale(0.96); }
        .bg-pattern { background-image: radial-gradient(#cbd5e1 1px, transparent 1px); background-size: 20px 20px; }
        .notice-slide { animation: slideDown 0.3s ease-out; }
        @keyframes slideDown { from { opacity:0; transform: translateY(-10px); } to { opacity:1; transform: translateY(0); } }
    </style>
</head>
<body class="h-screen w-full flex items-center justify-center bg-pattern text-gray-800 p-4">

    <div id="view-login" class="view active flex-col items-center w-full max-w-md">
        <div class="card text-center">
            <div class="text-blue-600 text-5xl mb-4"><i class="fa-solid fa-handcuffs"></i></div>
            <h1 class="text-3xl font-bold mb-2">Dilema do Prisioneiro</h1>
            <p class="text-gray-500 mb-6 text-sm">Insira seu nome para entrar na sala de espera.</p>
            <input type="text" id="playerName" placeholder="Seu Nome" class="w-full p-3 border border-gray-300 rounded-lg mb-4 focus:outline-none focus:ring-2 focus:ring-blue-500 text-center text-lg font-semibold" maxlength="15">
            <button onclick="joinLobby()" class="btn w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3 rounded-lg shadow-lg">Entrar</button>
        </div>
    </div>

    <div id="view-lobby" class="view flex-col items-center w-full max-w-md">
        <div class="card text-center">
            <h2 class="text-2xl font-bold mb-2">Sala de Espera</h2>
            <div class="bg-gray-100 rounded-lg p-6 mb-6">
                <i class="fa-solid fa-users text-4xl text-gray-400 mb-2"></i>
                <p class="text-gray-600 font-semibold"><span id="lobbyCount" class="text-blue-600 text-xl font-bold">1</span> jogadores online</p>
            </div>
            <button onclick="startMatchmaking()" class="btn w-full bg-green-500 hover:bg-green-600 text-white font-bold py-3 rounded-lg shadow-lg text-lg">Iniciar Partida</button>
        </div>
    </div>

    <div id="view-searching" class="view flex-col items-center w-full max-w-md">
        <div class="card text-center">
            <div class="mb-6"><i class="fa-solid fa-circle-notch fa-spin text-5xl text-blue-500"></i></div>
            <h2 class="text-xl font-bold mb-2">Procurando Oponente...</h2>
            <p class="text-gray-500 text-sm">Aguarde enquanto conectamos você a outro jogador.</p>
        </div>
    </div>

    <div id="view-game" class="view flex-col items-center w-full max-w-lg">
        <div class="card relative">
            <div class="flex justify-between items-center border-b pb-4 mb-4">
                <div class="text-center">
                    <p class="text-xs text-gray-500 uppercase font-bold tracking-wider">Você</p>
                    <p id="myScoreDisplay" class="text-3xl font-black text-blue-600">0</p>
                </div>
                <div class="text-center px-4 bg-gray-100 rounded-full py-1">
                    <p class="text-sm font-bold text-gray-700">Rodada <span id="roundDisplay">1</span>/10</p>
                </div>
                <div class="text-center">
                    <p class="text-xs text-gray-500 uppercase font-bold tracking-wider">Oponente</p>
                    <p id="opScoreDisplay" class="text-3xl font-black text-red-500">0</p>
                </div>
            </div>
            
            <!-- Alerta de resultado da rodada na própria tela -->
            <div id="inlineResult" class="hidden notice-slide bg-blue-50 border border-blue-200 text-blue-800 text-sm font-medium p-3 rounded-lg mb-4 text-center">
                <!-- Mensagem de resultado inserida via JS -->
            </div>

            <div id="gameStatus" class="text-center text-sm font-semibold text-gray-600 h-6 mb-4">
                Sua vez de escolher!
            </div>

            <div class="flex gap-4">
                <button id="btnCoop" onclick="playTurn('cooperate')" class="btn flex-1 bg-green-500 hover:bg-green-600 text-white font-bold py-4 rounded-xl shadow-md flex flex-col items-center">
                    <i class="fa-regular fa-handshake text-2xl mb-1"></i>
                    Cooperar
                </button>
                <button id="btnDefect" onclick="playTurn('defect')" class="btn flex-1 bg-red-500 hover:bg-red-600 text-white font-bold py-4 rounded-xl shadow-md flex flex-col items-center">
                    <i class="fa-solid fa-mask text-2xl mb-1"></i>
                    Trair
                </button>
            </div>
            
            <div class="mt-6 text-xs text-gray-400 text-center">
                C+C = 2 pts p/ ambos | T+T = 0 pts p/ ambos<br>
                C+T = C:0, T:3 pts
            </div>
        </div>
    </div>

    <div id="view-results" class="view flex-col items-center w-full max-w-md">
        <div class="card text-center">
            <h2 class="text-3xl font-black text-gray-800 mb-1">Fim de Jogo!</h2>
            <p id="finalMatchup" class="text-gray-500 mb-6 font-medium">Você vs Oponente</p>
            
            <div class="flex justify-around items-center mb-8 bg-gray-50 p-4 rounded-xl border border-gray-100">
                <div>
                    <p class="text-xs text-gray-500 uppercase font-bold">Sua Pontuação</p>
                    <p id="finalMyScore" class="text-4xl font-black text-blue-600">0</p>
                </div>
                <div class="text-2xl text-gray-300">|</div>
                <div>
                    <p class="text-xs text-gray-500 uppercase font-bold">Pontuação do Oponente</p>
                    <p id="finalOpScore" class="text-4xl font-black text-red-500">0</p>
                </div>
            </div>

            <div id="winnerText" class="text-xl font-bold mb-6"></div>
            
            <button onclick="location.reload()" class="btn w-full bg-gray-800 hover:bg-gray-900 text-white font-bold py-3 rounded-lg shadow-lg">Jogar Novamente</button>
        </div>
    </div>

    <script>
        let playerId = null;
        let currentMatchId = null;
        let opponentNameFinal = "Oponente";
        let pollInterval = null;

        // Troca as telas suavemente
        function switchView(viewId) {
            document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
            document.getElementById(viewId).classList.add('active');
        }

        // Função corrigida: Sempre envia o player_id corretamente!
        async function api(action, data = {}, method = 'POST') {
            const url = `?action=${action}${playerId ? '&player_id=' + playerId : ''}`;
            
            // Garantir que o player_id vá no corpo da requisição POST também
            if (playerId) data.player_id = playerId;
            
            const options = { method };
            if (method === 'POST') {
                options.headers = { 'Content-Type': 'application/json' };
                options.body = JSON.stringify(data);
            }
            try {
                const res = await fetch(url, options);
                return await res.json();
            } catch (e) {
                console.error("API Error:", e);
                return { success: false };
            }
        }

        function stopPolling() {
            if (pollInterval) clearInterval(pollInterval);
        }

        async function joinLobby() {
            const name = document.getElementById('playerName').value || 'Aluno';
            const res = await api('register', { name: name });
            if (res.success) {
                playerId = res.player_id;
                switchView('view-lobby');
                pollLobby();
                pollInterval = setInterval(pollLobby, 2000);
            }
        }

        async function pollLobby() {
            const res = await api('poll_lobby', {}, 'GET');
            if (res.success) {
                document.getElementById('lobbyCount').innerText = res.count;
            }
        }

        async function startMatchmaking() {
            stopPolling();
            switchView('view-searching');
            const res = await api('find_match');
            if (res.match_found) {
                setupGame(res.match_id);
            } else {
                pollInterval = setInterval(pollMatchmaking, 2000);
            }
        }

        async function pollMatchmaking() {
            const res = await api('poll_match', {}, 'GET');
            if (res.match_found) {
                stopPolling();
                setupGame(res.match_id);
            }
        }

        function setupGame(matchId) {
            currentMatchId = matchId;
            switchView('view-game');
            pollInterval = setInterval(pollGame, 1500);
            pollGame(); // primeira chamada imediata
        }

        async function pollGame() {
            const res = await fetch(`?action=get_match_state&player_id=${playerId}&match_id=${currentMatchId}`).then(r=>r.json());
            
            if (res.success) {
                if (res.game_over) {
                    showResults(res);
                    return;
                }

                // Salva o nome real para o fim do jogo, mas não exibe agora!
                opponentNameFinal = res.opponent_name;

                // Atualiza UI principal
                document.getElementById('roundDisplay').innerText = res.round;
                document.getElementById('myScoreDisplay').innerText = res.my_score;
                document.getElementById('opScoreDisplay').innerText = res.op_score;

                // Mensagem Inline de resultado da rodada anterior
                const inlineBox = document.getElementById('inlineResult');
                if (res.last_round_msg && !res.waiting_for_opponent) {
                    inlineBox.innerHTML = '<i class="fa-solid fa-info-circle mr-1"></i> ' + res.last_round_msg;
                    inlineBox.classList.remove('hidden');
                } else if (!res.waiting_for_opponent) {
                    inlineBox.classList.add('hidden'); // Ocultar se estiver na rodada 1 ou aguardando
                }

                const btnCoop = document.getElementById('btnCoop');
                const btnDefect = document.getElementById('btnDefect');
                const statusDiv = document.getElementById('gameStatus');

                // Gerencia botões baseado no status de espera
                if (res.waiting_for_opponent) {
                    btnCoop.disabled = true; btnCoop.classList.add('opacity-50', 'cursor-not-allowed');
                    btnDefect.disabled = true; btnDefect.classList.add('opacity-50', 'cursor-not-allowed');
                    statusDiv.innerHTML = `<span class="animate-pulse text-blue-600"><i class="fa-solid fa-hourglass-half"></i> Aguardando jogada do oponente...</span>`;
                    inlineBox.classList.add('hidden'); // Ocultar resultado anterior enquanto espera nova rodada
                } else {
                    btnCoop.disabled = false; btnCoop.classList.remove('opacity-50', 'cursor-not-allowed');
                    btnDefect.disabled = false; btnDefect.classList.remove('opacity-50', 'cursor-not-allowed');
                    statusDiv.innerHTML = "Sua vez de escolher!";
                }
            }
        }

        async function playTurn(choice) {
            document.getElementById('btnCoop').disabled = true;
            document.getElementById('btnDefect').disabled = true;
            document.getElementById('inlineResult').classList.add('hidden'); // Limpa msg ao jogar
            
            await api('play_turn', { choice: choice });
            pollGame(); // Atualiza a tela para mostrar "Aguardando"
        }

        function showResults(data) {
            stopPolling();
            switchView('view-results');
            
            // O Mistério é revelado! Mostramos o nome do oponente.
            document.getElementById('finalMatchup').innerText = `Você vs ${opponentNameFinal}`;
            
            document.getElementById('finalMyScore').innerText = data.my_score;
            document.getElementById('finalOpScore').innerText = data.op_score;
            
            const wt = document.getElementById('winnerText');
            if (data.my_score > data.op_score) {
                wt.innerHTML = `<span class="text-green-500"><i class="fa-solid fa-trophy"></i> Você Venceu!</span>`;
            } else if (data.op_score > data.my_score) {
                wt.innerHTML = `<span class="text-red-500"><i class="fa-solid fa-skull-crossbones"></i> Você Perdeu!</span>`;
            } else {
                wt.innerHTML = `<span class="text-blue-500"><i class="fa-solid fa-handshake"></i> Empate!</span>`;
            }
        }
    </script>
</body>
</html>
