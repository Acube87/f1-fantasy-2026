<?php
// Read-only season report data. Never recalculates scores or unlocks badges.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/achievements.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$user = getCurrentUser();
if (!$user || (empty($user['is_admin']) && $user['username'] !== 'Angrycube')) {
    http_response_code(403);
    exit('Admin access required.');
}

if (!isset($_GET['download'])) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta name="viewport" content="width=device-width,initial-scale=1"><title>2026 season report export</title><body style="font:16px system-ui;max-width:700px;margin:60px auto;padding:24px"><h1>2026 season report</h1><p>Download a read-only snapshot of player statistics, first-place predictions and unlocked achievements. No account credentials or email addresses are included.</p><a href="?download=1">Download season report data</a></body></html>';
    exit;
}

$db = getDB();
$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
try {
    $races = $db->query("SELECT id, race_number, race_name, country, circuit_name, race_date, status FROM races WHERE race_date >= '2026-01-01' AND race_date < '2027-01-01' ORDER BY race_date")->fetch_all(MYSQLI_ASSOC);
    $raceMap = [];
    foreach ($races as &$race) {
        $race['double_points'] = isDoublePointsRace($race);
        $raceMap[$race['id']] = $race;
    }
    unset($race);
    $players = $db->query('SELECT u.id, u.username, u.full_name, COALESCE(t.total_points, 0) AS leaderboard_points FROM users u LEFT JOIN user_totals t ON t.user_id = u.id ORDER BY leaderboard_points DESC, u.username')->fetch_all(MYSQLI_ASSOC);
    foreach ($players as &$player) {
        $id = (int)$player['id'];
        $season = "r.race_date >= '2026-01-01' AND r.race_date < '2027-01-01'";
        $player['scores'] = $db->query("SELECT s.race_id, s.total_points, s.driver_points, s.constructor_points, s.top3_bonus, s.constructor_top3_bonus FROM scores s JOIN races r ON r.id=s.race_id WHERE s.user_id=$id AND $season ORDER BY r.race_date")->fetch_all(MYSQLI_ASSOC);
        $player['entries'] = $db->query("SELECT p.race_id, COUNT(*) AS driver_picks, SUM(CASE WHEN rr.position IS NOT NULL THEN 1 ELSE 0 END) AS scored_picks, SUM(CASE WHEN p.predicted_position=rr.position THEN 1 ELSE 0 END) AS exact_picks FROM predictions p JOIN races r ON r.id=p.race_id LEFT JOIN race_results rr ON rr.race_id=p.race_id AND rr.driver_id=p.driver_id WHERE p.user_id=$id AND $season GROUP BY p.race_id ORDER BY p.race_id")->fetch_all(MYSQLI_ASSOC);
        $wins = $db->query("SELECT p.race_id, p.driver_id, p.driver_name, rr.position AS actual_position FROM predictions p JOIN races r ON r.id=p.race_id LEFT JOIN race_results rr ON rr.race_id=p.race_id AND rr.driver_id=p.driver_id WHERE p.user_id=$id AND p.predicted_position=1 AND $season ORDER BY r.race_date")->fetch_all(MYSQLI_ASSOC);
        foreach ($wins as &$pick) {
            $pick = raceDriverNames($raceMap[$pick['race_id']], [$pick])[0];
        }
        unset($pick);
        $player['winner_picks'] = $wins;
        $player['team_winner_picks'] = $db->query("SELECT p.race_id, p.constructor_id, p.constructor_name FROM constructor_predictions p JOIN races r ON r.id=p.race_id WHERE p.user_id=$id AND p.predicted_position=1 AND $season ORDER BY r.race_date")->fetch_all(MYSQLI_ASSOC);
        $player['achievements'] = getUserAchievements($id, $db);
    }
    unset($player);
    $catalog = $db->query('SELECT * FROM achievements ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $db->commit();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="scanerrific-2026-season-data.json"');
    echo json_encode(['season'=>2026, 'exported_at'=>gmdate('c'), 'races'=>$races, 'players'=>$players, 'achievement_catalog'=>$catalog], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    $db->rollback();
    http_response_code(500);
    error_log('Season export failed: ' . $e->getMessage());
    echo 'Season export failed. Please try again.';
}
