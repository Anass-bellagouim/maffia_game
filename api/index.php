<?php
// api/index.php
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  header('Access-Control-Allow-Origin: *');
  header('Access-Control-Allow-Headers: Content-Type');
  exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ---------------- Helpers ----------------
function randCode($len=6) {
  $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
  $out = '';
  for ($i=0; $i<$len; $i++) $out .= $chars[random_int(0, strlen($chars)-1)];
  return $out;
}
function randToken($len=32) { return bin2hex(random_bytes($len/2)); }
function getJsonInput() {
  $raw = file_get_contents('php://input');
  $data = json_decode($raw, true);
  return is_array($data) ? $data : [];
}
function input($key) {
  $json = getJsonInput();
  return $_POST[$key] ?? $_GET[$key] ?? $json[$key] ?? null;
}
function requireAuth(PDO $pdo, $game_id, $player_id, $token) {
  $stmt = $pdo->prepare("SELECT * FROM players WHERE id=? AND game_id=? AND secret_token=?");
  $stmt->execute([$player_id, $game_id, $token]);
  $player = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$player) jsonOut(['error' => 'unauthorized'], 403);
  return $player;
}
function getGame(PDO $pdo, $game_id) {
  $stmt = $pdo->prepare("SELECT * FROM games WHERE id=?");
  $stmt->execute([$game_id]);
  return $stmt->fetch(PDO::FETCH_ASSOC);
}
function addEvent(PDO $pdo, $game_id, $day, $type, $message, $recipient_id=null) {
  $stmt = $pdo->prepare("INSERT INTO events (game_id, day_number, type, message, recipient_player_id) VALUES (?,?,?,?,?)");
  $stmt->execute([$game_id, $day, $type, $message, $recipient_id]);
}
function alivePlayers(PDO $pdo, $game_id) {
  $stmt = $pdo->prepare("SELECT * FROM players WHERE game_id=? AND is_alive=1 ORDER BY id");
  $stmt->execute([$game_id]);
  return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function roleList(PDO $pdo, $game_id, $role, $onlyAlive=true) {
  $q = "SELECT * FROM players WHERE game_id=? AND role=?";
  if ($onlyAlive) $q .= " AND is_alive=1";
  $stmt = $pdo->prepare($q);
  $stmt->execute([$game_id, $role]);
  return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function setPhase(PDO $pdo, $game_id, $phase) {
  $stmt = $pdo->prepare("UPDATE games SET phase=? WHERE id=?");
  $stmt->execute([$phase, $game_id]);
}
function setDay(PDO $pdo, $game_id, $day) {
  $stmt = $pdo->prepare("UPDATE games SET day_number=? WHERE id=?");
  $stmt->execute([$day, $game_id]);
}
function checkWin(PDO $pdo, $game_id) {
  $alive = alivePlayers($pdo, $game_id);
  $mafia = array_values(array_filter($alive, fn($p) => $p['role'] === 'mafia'));
  $civs  = array_values(array_filter($alive, fn($p) => $p['role'] !== 'mafia'));
  if (count($mafia) === 0) return 'citizens';
  if (count($mafia) >= count($civs)) return 'mafia';
  return null;
}
function endGame(PDO $pdo, $game_id, $winner) {
  $stmt = $pdo->prepare("UPDATE games SET phase='ended', winner=? WHERE id=?");
  $stmt->execute([$winner, $game_id]);
}
function roleName($role) {
  switch ($role) {
    case 'mafia': return 'مافيا 😈';
    case 'doctor': return 'طبيب 🩺';
    case 'detective': return 'محقق 🕵️';
    default: return 'مواطن 🧑';
  }
}

// --------------- Assign Roles ---------------
function assignRoles(PDO $pdo, $game_id) {
  $players = alivePlayers($pdo, $game_id);
  $count = count($players);
  if ($count < 6) return ['ok'=>false, 'error'=>'6 لاعبين على الأقل'];

  // 1 مافيا لكل ~4 لاعبين (بحد أدنى 1)، + طبيب + محقق إن توفر العدد
  $numMafia = max(1, floor($count / 4));
  $roles = array_fill(0, $numMafia, 'mafia');
  if ($count >= 5) $roles[] = 'doctor';
  if ($count >= 6) $roles[] = 'detective';
  while (count($roles) < $count) $roles[] = 'citizen';
  shuffle($roles);

  $pdo->beginTransaction();
  try {
    foreach ($players as $i => $p) {
      $pdo->prepare("UPDATE players SET role=? WHERE id=?")->execute([$roles[$i], $p['id']]);
      addEvent($pdo, $game_id, 0, 'private', "دورك: " . roleName($roles[$i]), $p['id']);
    }
    // ابدأ الليلة الأولى (لا تحركات – الماستر يدوز النهار بزر)
    setPhase($pdo, $game_id, 'night');
    setDay($pdo, $game_id, 1);
    addEvent($pdo, $game_id, 1, 'narrator', "الليلة الأولى 🌙: كل واحد عرف دوره. لا تحركات. المضيف فقط يقدر يبدأ النهار.");
    $pdo->commit();
  } catch (Exception $e) {
    $pdo->rollBack();
    return ['ok'=>false, 'error'=>$e->getMessage()];
  }
  return ['ok'=>true];
}

// --------------- Game State ---------------
function getLatestNarration(PDO $pdo, $game_id) {
  $stmt = $pdo->prepare("SELECT message FROM events WHERE game_id=? AND type='narrator' ORDER BY id DESC LIMIT 1");
  $stmt->execute([$game_id]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  return $row ? $row['message'] : '';
}
function getPrivateMsgs(PDO $pdo, $game_id, $player_id) {
  $stmt = $pdo->prepare("SELECT message, created_at FROM events WHERE game_id=? AND recipient_player_id=? AND type='private' ORDER BY id DESC LIMIT 5");
  $stmt->execute([$game_id, $player_id]);
  return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
function gameState(PDO $pdo, $game_id, $player_id) {
  $game = getGame($pdo, $game_id);
  $stmt = $pdo->prepare("SELECT id,name,avatar_url,is_alive,role FROM players WHERE game_id=? ORDER BY id");
  $stmt->execute([$game_id]);
  $players = $stmt->fetchAll(PDO::FETCH_ASSOC);

  $you = null; $mafiaIds = [];
  foreach ($players as $p) if ($p['role'] === 'mafia') $mafiaIds[] = (int)$p['id'];
  foreach ($players as &$p) {
    $p['id'] = (int)$p['id'];
    $p['is_alive'] = (int)$p['is_alive'] === 1;
    if ($p['id'] == $player_id) $you = $p; else unset($p['role']);
  }
  unset($p);

  $day = (int)$game['day_number'];
  $phase = $game['phase'];

  // action flags
  $myNightSubmitted = false; $myDayVoted = false;
  if ($phase === 'night') {
    $stmt = $pdo->prepare("SELECT COUNT(*) c FROM night_actions WHERE game_id=? AND day_number=? AND actor_player_id=?");
    $stmt->execute([$game_id, $day, $player_id]);
    $myNightSubmitted = ($stmt->fetchColumn() > 0);
  } elseif ($phase === 'day') {
    $stmt = $pdo->prepare("SELECT COUNT(*) c FROM day_votes WHERE game_id=? AND day_number=? AND voter_player_id=?");
    $stmt->execute([$game_id, $day, $player_id]);
    $myDayVoted = ($stmt->fetchColumn() > 0);
  }

  // allowed targets
  $allowedTargets = [];
  $alive = array_values(array_filter($players, fn($pl)=>$pl['is_alive']));
  $aliveIds = array_map(fn($pl)=>$pl['id'], $alive);
  if ($you && $you['is_alive']) {
    if ($phase === 'night') {
      if ($day === 1) {
        $allowedTargets = []; // لا تحركات
      } else {
        switch ($you['role']) {
          case 'mafia':     $allowedTargets = array_values(array_filter($aliveIds, fn($id)=>$id != $player_id)); break;
          case 'doctor':    $allowedTargets = $aliveIds; break;
          case 'detective': $allowedTargets = array_values(array_filter($aliveIds, fn($id)=>$id != $player_id)); break;
        }
      }
    } elseif ($phase === 'day') {
      $allowedTargets = array_values(array_filter($aliveIds, fn($id)=>$id != $player_id));
    }
  }

  return [
    'game' => [
      'id' => (int)$game['id'],
      'code' => $game['code'],
      'phase' => $phase,
      'day_number' => $day,
      'winner' => $game['winner'],
    ],
    'you' => [
      'id' => $you['id'] ?? null,
      'name' => $you['name'] ?? '',
      'role' => $you['role'] ?? null,
      'is_alive' => $you['is_alive'] ?? false,
      'is_host' => ((int)$game['host_player_id'] === (int)$player_id),
      'mafia_teammates' => (isset($you['role']) && $you['role']==='mafia' && $day >= 2) ? $mafiaIds : [],
    ],
    'players' => $players,
    'narrator' => getLatestNarration($pdo, $game_id),
    'private_messages' => getPrivateMsgs($pdo, $game_id, $player_id),
    'actions' => [
      'allowed_targets' => $allowedTargets,
      'night_submitted' => $myNightSubmitted,
      'day_voted' => $myDayVoted,
    ]
  ];
}

// --------------- Night Resolution ---------------
function resolveNightIfReady(PDO $pdo, $game_id) {
  $game = getGame($pdo, $game_id);
  if ($game['phase'] !== 'night') return;
  $day = (int)$game['day_number'];

  // ليلة 1: لا انتقال تلقائي (المضيف يضغط زر)
  if ($day === 1) return;

  // من ليلة 2 وما بعده
  $aliveMafia = roleList($pdo, $game_id, 'mafia', true);
  $aliveMafiaIds = array_map(fn($p)=>(int)$p['id'], $aliveMafia);
  if (count($aliveMafiaIds) > 0) {
    $in = implode(',', array_fill(0, count($aliveMafiaIds), '?'));
    $stmt = $pdo->prepare("SELECT DISTINCT actor_player_id FROM night_actions
                           WHERE game_id=? AND day_number=? AND action_type='mafia_kill'
                           AND actor_player_id IN ($in)");
    $params = array_merge([$game_id, $day], $aliveMafiaIds);
    $stmt->execute($params);
    $voters = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($voters) < count($aliveMafiaIds)) return;
  }

  // هدف المافيا
  $stmt = $pdo->prepare("SELECT target_player_id, COUNT(*) c FROM night_actions
                         WHERE game_id=? AND day_number=? AND action_type='mafia_kill'
                         GROUP BY target_player_id");
  $stmt->execute([$game_id, $day]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  $target = null; $max=-1;
  foreach ($rows as $r) { if ((int)$r['c']>$max) { $max=(int)$r['c']; $target=(int)$r['target_player_id']; } }

  // الطبيب
  $stmt = $pdo->prepare("SELECT target_player_id FROM night_actions
                         WHERE game_id=? AND day_number=? AND action_type='doctor_save'
                         ORDER BY id DESC LIMIT 1");
  $stmt->execute([$game_id, $day]);
  $saved = $stmt->fetchColumn(); $saved = $saved ? (int)$saved : null;

  // تنفيذ القتل
  $killedId = null;
  if ($target && $target !== $saved) {
    $pdo->prepare("UPDATE players SET is_alive=0 WHERE id=? AND game_id=?")->execute([$target, $game_id]);
    $killedId = $target;
  }

  // صباح الخبر
  if ($killedId) {
    $stmt = $pdo->prepare("SELECT name FROM players WHERE id=?");
    $stmt->execute([$killedId]);
    $name = $stmt->fetchColumn();
    addEvent($pdo, $game_id, $day, 'narrator', "الصباح حل 🌤️، مات اللاعب: {$name}");
  } else {
    addEvent($pdo, $game_id, $day, 'narrator', "الصباح حل 🌤️، لم يمت أحد هذه الليلة");
  }

  // فوز؟
  $winner = checkWin($pdo, $game_id);
  if ($winner) {
    endGame($pdo, $game_id, $winner);
    addEvent($pdo, $game_id, $day, 'narrator', $winner==='mafia' ? "المافيا فازت 😈" : "المدنيون فازوا 🏆");
    return;
  }

  setPhase($pdo, $game_id, 'day');
  addEvent($pdo, $game_id, $day, 'narrator', "وقت النقاش والتصويت 🗳️");
}

// --------------- Day Resolution ---------------
function resolveDayIfReady(PDO $pdo, $game_id) {
  $game = getGame($pdo, $game_id);
  if ($game['phase'] !== 'day') return;

  $day = (int)$game['day_number'];
  $alive = alivePlayers($pdo, $game_id);
  $aliveIds = array_map(fn($p)=>(int)$p['id'], $alive);
  if (count($aliveIds) === 0) return;

  $in = implode(',', array_fill(0, count($aliveIds), '?'));
  $stmt = $pdo->prepare("SELECT COUNT(DISTINCT voter_player_id) c FROM day_votes
                         WHERE game_id=? AND day_number=? AND voter_player_id IN ($in)");
  $params = array_merge([$game_id, $day], $aliveIds);
  $stmt->execute($params);
  $countVoters = (int)$stmt->fetchColumn();
  if ($countVoters < count($aliveIds)) return;

  if ($day === 1) {
    // لا إقصاء — مر لليلة 2
    setPhase($pdo, $game_id, 'night');
    setDay($pdo, $game_id, 2);
    addEvent($pdo, $game_id, 2, 'narrator', "الليل الثاني 🌙: المافيا تعرفت على بعضها وتقدر تبدأ القتل، الطبيب يحمي، المحقق يحقق.");
    return;
  }

  // من اليوم 2: احسب الأصوات
  $stmt = $pdo->prepare("SELECT target_player_id, COUNT(*) c FROM day_votes
                         WHERE game_id=? AND day_number=?
                         GROUP BY target_player_id ORDER BY c DESC");
  $stmt->execute([$game_id, $day]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

  $lynchId = null;
  if ($rows && (count($rows)===1 || (int)$rows[0]['c'] > (int)$rows[1]['c'])) {
    $lynchId = (int)$rows[0]['target_player_id'];
  }

  if ($lynchId) {
    $pdo->prepare("UPDATE players SET is_alive=0 WHERE id=? AND game_id=?")->execute([$lynchId, $game_id]);
    $stmt = $pdo->prepare("SELECT name, role FROM players WHERE id=?");
    $stmt->execute([$lynchId]);
    $info = $stmt->fetch(PDO::FETCH_ASSOC);
    $roleShown = ['mafia'=>'مافيا 😈','doctor'=>'طبيب 🩺','detective'=>'محقق 🕵️','citizen'=>'مواطن 🧑'][$info['role']] ?? $info['role'];
    addEvent($pdo, $game_id, $day, 'narrator', "تم إعدام: {$info['name']} ⚖️ — دوره الحقيقي: {$roleShown}");
  } else {
    addEvent($pdo, $game_id, $day, 'narrator', "لم يتم الاتفاق على أحد اليوم 🤷‍♂️");
  }

  $winner = checkWin($pdo, $game_id);
  if ($winner) {
    endGame($pdo, $game_id, $winner);
    addEvent($pdo, $game_id, $day, 'narrator', $winner==='mafia' ? "المافيا فازت 😈" : "المدنيون فازوا 🏆");
    return;
  }

  setPhase($pdo, $game_id, 'night');
  setDay($pdo, $game_id, $day + 1);
  addEvent($pdo, $game_id, $day + 1, 'narrator', "الليل يبدأ... 👁️‍🗨️");
}

// ---------------- Routes ----------------
switch ($action) {
  case 'create_game': {
    $name = trim(input('name') ?? '');
    if ($name === '') jsonOut(['error' => 'name_required'], 400);

    do {
      $code = randCode(6);
      $stmt = $pdo->prepare("SELECT COUNT(*) FROM games WHERE code=?");
      $stmt->execute([$code]);
      $exists = (int)$stmt->fetchColumn() > 0;
    } while ($exists);

    $pdo->beginTransaction();
    try {
      $pdo->prepare("INSERT INTO games (code, phase) VALUES (?, 'waiting')")->execute([$code]);
      $game_id = (int)$pdo->lastInsertId();

      $token = randToken();
      $pdo->prepare("INSERT INTO players (game_id, name, secret_token) VALUES (?,?,?)")->execute([$game_id, $name, $token]);
      $player_id = (int)$pdo->lastInsertId();
      $pdo->prepare("UPDATE games SET host_player_id=? WHERE id=?")->execute([$player_id, $game_id]);

      $pdo->commit();
      jsonOut(['ok'=>true, 'game_id'=>$game_id, 'code'=>$code, 'player_id'=>$player_id, 'token'=>$token]);
    } catch (Exception $e) {
      $pdo->rollBack();
      jsonOut(['error'=>'failed_create', 'details'=>$e->getMessage()], 500);
    }
    break;
  }

  case 'join_game': {
    $code = strtoupper(trim(input('code') ?? ''));
    $name = trim(input('name') ?? '');
    if ($code==='' || $name==='') jsonOut(['error' => 'code_or_name_missing'], 400);

    $stmt = $pdo->prepare("SELECT * FROM games WHERE code=?");
    $stmt->execute([$code]);
    $game = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$game) jsonOut(['error'=>'game_not_found'], 404);
    if ($game['phase'] !== 'waiting') jsonOut(['error'=>'game_already_started'], 400);

    $token = randToken();
    $pdo->prepare("INSERT INTO players (game_id, name, secret_token) VALUES (?,?,?)")->execute([(int)$game['id'], $name, $token]);
    $player_id = (int)$pdo->lastInsertId();

    jsonOut(['ok'=>true, 'game_id'=>(int)$game['id'], 'code'=>$code, 'player_id'=>$player_id, 'token'=>$token]);
    break;
  }

  case 'start_game': {
    $game_id = (int)input('game_id');
    $player_id = (int)input('player_id');
    $token = input('token');

    $me = requireAuth($pdo, $game_id, $player_id, $token);
    $game = getGame($pdo, $game_id);

    if ((int)$game['host_player_id'] !== (int)$player_id) jsonOut(['error'=>'not_host'], 403);
    if ($game['phase'] !== 'waiting') jsonOut(['error'=>'already_started'], 400);

    $res = assignRoles($pdo, $game_id);
    if (!$res['ok']) jsonOut(['error'=>$res['error']], 400);

    jsonOut(['ok'=>true]);
    break;
  }

  case 'get_state': {
    $game_id = (int)($_GET['game_id'] ?? input('game_id'));
    $player_id = (int)($_GET['player_id'] ?? input('player_id'));
    $token = $_GET['token'] ?? input('token');
    requireAuth($pdo, $game_id, $player_id, $token);
    jsonOut(gameState($pdo, $game_id, $player_id));
    break;
  }

  case 'submit_night_action': {
    $game_id = (int)input('game_id');
    $player_id = (int)input('player_id');
    $token = input('token');
    $target_id = (int)input('target_id');

    $me = requireAuth($pdo, $game_id, $player_id, $token);
    $game = getGame($pdo, $game_id);
    if ($game['phase'] !== 'night') jsonOut(['error'=>'not_night'], 400);
    if ((int)$me['is_alive'] !== 1) jsonOut(['error'=>'dead_player'], 400);

    $day = (int)$game['day_number'];
    if ($day === 1) jsonOut(['error'=>'no_actions_night1'], 400); // لا تحركات في ليلة 1

    $stmt = $pdo->prepare("SELECT is_alive FROM players WHERE id=? AND game_id=?");
    $stmt->execute([$target_id, $game_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['is_alive'] !== 1) jsonOut(['error'=>'invalid_target'], 400);

    $role = $me['role'];
    $type = null;
    if ($role === 'mafia') $type = 'mafia_kill';
    elseif ($role === 'doctor') $type = 'doctor_save';
    elseif ($role === 'detective') $type = 'detective_check';
    else jsonOut(['error'=>'no_night_action_for_role'], 400);

    $stmt = $pdo->prepare("INSERT INTO night_actions (game_id, day_number, actor_player_id, action_type, target_player_id)
      VALUES (?,?,?,?,?)
      ON DUPLICATE KEY UPDATE target_player_id=VALUES(target_player_id)");
    $stmt->execute([$game_id, $day, $player_id, $type, $target_id]);

    if ($type === 'detective_check') {
      $stmt = $pdo->prepare("SELECT role,name FROM players WHERE id=?");
      $stmt->execute([$target_id]);
      $info = $stmt->fetch(PDO::FETCH_ASSOC);
      $msg = "نتيجة التحقيق: {$info['name']} " . ($info['role']==='mafia' ? "مافيا 😈" : "ليس مافيا ✅");
      addEvent($pdo, $game_id, $day, 'private', $msg, $player_id);
    }

    resolveNightIfReady($pdo, $game_id);
    jsonOut(['ok'=>true]);
    break;
  }

  case 'submit_vote': {
    $game_id = (int)input('game_id');
    $player_id = (int)input('player_id');
    $token = input('token');
    $target_id = (int)input('target_id');

    $me = requireAuth($pdo, $game_id, $player_id, $token);
    $game = getGame($pdo, $game_id);
    if ($game['phase'] !== 'day') jsonOut(['error'=>'not_day'], 400);
    if ((int)$me['is_alive'] !== 1) jsonOut(['error'=>'dead_player'], 400);

    $stmt = $pdo->prepare("SELECT is_alive FROM players WHERE id=? AND game_id=?");
    $stmt->execute([$target_id, $game_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['is_alive'] !== 1 || $target_id === $player_id) jsonOut(['error'=>'invalid_target'], 400);

    $day = (int)$game['day_number'];
    $stmt = $pdo->prepare("INSERT INTO day_votes (game_id, day_number, voter_player_id, target_player_id)
      VALUES (?,?,?,?)
      ON DUPLICATE KEY UPDATE target_player_id=VALUES(target_player_id)");
    $stmt->execute([$game_id, $day, $player_id, $target_id]);

    resolveDayIfReady($pdo, $game_id);
    jsonOut(['ok'=>true]);
    break;
  }

  // زر المضيف لبدء النهار في اليوم 1
  case 'advance_day1': {
    $game_id = (int)input('game_id');
    $player_id = (int)input('player_id');
    $token = input('token');

    $me = requireAuth($pdo, $game_id, $player_id, $token);
    $game = getGame($pdo, $game_id);

    if ((int)$game['host_player_id'] !== (int)$player_id) jsonOut(['error' => 'not_host'], 403);
    if ($game['phase'] !== 'night' || (int)$game['day_number'] !== 1) jsonOut(['error' => 'invalid_phase'], 400);

    setPhase($pdo, $game_id, 'day');
    addEvent($pdo, $game_id, 1, 'narrator', "النهار الأول ☀️: كل واحد يشك فواحد (لا إقصاء اليوم).");
    jsonOut(['ok' => true]);
    break;
  }

  default:
    jsonOut(['error'=>'unknown_action'], 404);
}
