<?php

namespace MeshCore\Repositories;

use MeshCore\Contracts\BotRepositoryInterface;
use PDO;

/**
 * Class BotRepository
 *
 * Atsakinga už ESP32 botų (vartų / stočių) valdymą 'bots' lentelėje pagal SRP.
 */
class BotRepository implements BotRepositoryInterface
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Grąžina visų botų sąrašą
     */
    public function getAllBots(): array
    {
        try {
            $stmt = $this->pdo->query("SELECT * FROM bots ORDER BY bot_id ASC");
            return $stmt->fetchAll() ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Grąžina visų botų sąrašą su priskirtų mazgų skaičiumi
     */
    public function getBotsWithNodeCounts(): array
    {
        try {
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $disabledCond = ($driver === 'pgsql') ? 'n.is_disabled = true' : '(n.is_disabled = 1 OR n.is_disabled = true)';

            $sql = <<<SQL
            SELECT 
                b.*,
                COUNT(n.id) AS total_nodes_count,
                SUM(CASE WHEN n.is_repeater = 1 OR n.is_repeater = true THEN 1 ELSE 0 END) AS repeaters_count,
                SUM(CASE WHEN NOT ({$disabledCond}) THEN 1 ELSE 0 END) AS active_nodes_count
            FROM bots b
            LEFT JOIN nodes n ON LOWER(b.bot_id) = LOWER(n.bot_id)
            GROUP BY b.id
            ORDER BY b.bot_id ASC
SQL;
            $stmt = $this->pdo->query($sql);
            return $stmt->fetchAll() ?: [];
        } catch (\Throwable $e) {
            return $this->getAllBots();
        }
    }

    /**
     * Suranda botą pagal bot_id (pvz. 'KLP')
     */
    public function getBotById(string $botId): ?array
    {
        $cleanId = strtoupper(substr(trim($botId), 0, 32));
        if (empty($cleanId)) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare("SELECT * FROM bots WHERE UPPER(bot_id) = :bot_id LIMIT 1");
            $stmt->execute([':bot_id' => $cleanId]);
            $row = $stmt->fetch();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Suranda botą pagal viešąjį raktą
     */
    public function getBotByPublicKey(string $publicKey): ?array
    {
        $cleanKey = strtolower(trim($publicKey));
        if (empty($cleanKey)) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare("SELECT * FROM bots WHERE LOWER(public_key) = :public_key LIMIT 1");
            $stmt->execute([':public_key' => $cleanKey]);
            $row = $stmt->fetch();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Sukuria naują botą
     */
    public function createBot(array $data): bool
    {
        $botId = strtoupper(substr(trim((string)($data['bot_id'] ?? '')), 0, 32));
        if (empty($botId)) {
            return false;
        }

        $name = !empty($data['name']) ? trim((string)$data['name']) : "Botas {$botId}";
        $publicKey = !empty($data['public_key']) ? strtolower(trim((string)$data['public_key'])) : null;
        $enabled = isset($data['enabled']) ? (!empty($data['enabled']) ? 1 : 0) : 1;
        $lat = (isset($data['latitude']) && $data['latitude'] !== '' && $data['latitude'] !== null) ? (float)$data['latitude'] : null;
        $lon = (isset($data['longitude']) && $data['longitude'] !== '' && $data['longitude'] !== null) ? (float)$data['longitude'] : null;
        $intervalMins = (isset($data['telemetry_interval_mins']) && $data['telemetry_interval_mins'] !== '' && $data['telemetry_interval_mins'] !== null && (int)$data['telemetry_interval_mins'] > 0)
            ? (int)$data['telemetry_interval_mins']
            : null;
        $retryIntervalMins = (isset($data['retry_interval_mins']) && $data['retry_interval_mins'] !== '' && $data['retry_interval_mins'] !== null && (int)$data['retry_interval_mins'] > 0)
            ? (int)$data['retry_interval_mins']
            : null;
        $hourStart = (isset($data['active_hour_start']) && $data['active_hour_start'] !== '' && $data['active_hour_start'] !== null && is_numeric($data['active_hour_start']))
            ? max(0, min(23, (int)$data['active_hour_start']))
            : null;
        $hourEnd = (isset($data['active_hour_end']) && $data['active_hour_end'] !== '' && $data['active_hour_end'] !== null && is_numeric($data['active_hour_end']))
            ? max(0, min(23, (int)$data['active_hour_end']))
            : null;
        $description = !empty($data['description']) ? trim((string)$data['description']) : null;

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        $sql = <<<SQL
        INSERT INTO bots (bot_id, name, public_key, enabled, latitude, longitude, telemetry_interval_mins, retry_interval_mins, active_hour_start, active_hour_end, description, created_at)
        VALUES (:bot_id, :name, :public_key, :enabled, :latitude, :longitude, :telemetry_interval_mins, :retry_interval_mins, :active_hour_start, :active_hour_end, :description, CURRENT_TIMESTAMP)
SQL;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':bot_id', $botId);
            $stmt->bindValue(':name', $name);
            $stmt->bindValue(':public_key', $publicKey);
            if ($driver === 'pgsql') {
                $stmt->bindValue(':enabled', $enabled ? true : false, PDO::PARAM_BOOL);
            } else {
                $stmt->bindValue(':enabled', $enabled, PDO::PARAM_INT);
            }
            $stmt->bindValue(':latitude', $lat);
            $stmt->bindValue(':longitude', $lon);
            $stmt->bindValue(':telemetry_interval_mins', $intervalMins, $intervalMins === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':retry_interval_mins', $retryIntervalMins, $retryIntervalMins === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':active_hour_start', $hourStart, $hourStart === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':active_hour_end', $hourEnd, $hourEnd === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $stmt->bindValue(':description', $description);

            return $stmt->execute();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Atnaujina boto informaciją
     */
    public function updateBot(string $botId, array $data): bool
    {
        $cleanId = strtoupper(substr(trim($botId), 0, 32));
        if (empty($cleanId)) {
            return false;
        }

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sets = [];
        $params = [':original_bot_id' => $cleanId];

        if (array_key_exists('new_bot_id', $data) && !empty($data['new_bot_id'])) {
            $newId = strtoupper(substr(trim((string)$data['new_bot_id']), 0, 32));
            if ($newId !== $cleanId) {
                $sets[] = "bot_id = :new_bot_id";
                $params[':new_bot_id'] = $newId;
            }
        }

        if (array_key_exists('name', $data)) {
            $sets[] = "name = :name";
            $params[':name'] = ($data['name'] !== null && $data['name'] !== '') ? trim((string)$data['name']) : null;
        }

        if (array_key_exists('public_key', $data)) {
            $sets[] = "public_key = :public_key";
            $params[':public_key'] = ($data['public_key'] !== null && $data['public_key'] !== '') ? strtolower(trim((string)$data['public_key'])) : null;
        }

        if (array_key_exists('enabled', $data)) {
            $en = !empty($data['enabled']) ? 1 : 0;
            if ($driver === 'pgsql') {
                $sets[] = "enabled = :enabled";
                $params[':enabled'] = $en ? 'true' : 'false';
            } else {
                $sets[] = "`enabled` = :enabled";
                $params[':enabled'] = $en;
            }
        }

        if (array_key_exists('latitude', $data)) {
            $sets[] = "latitude = :latitude";
            $params[':latitude'] = ($data['latitude'] !== null && $data['latitude'] !== '') ? (float)$data['latitude'] : null;
        }

        if (array_key_exists('longitude', $data)) {
            $sets[] = "longitude = :longitude";
            $params[':longitude'] = ($data['longitude'] !== null && $data['longitude'] !== '') ? (float)$data['longitude'] : null;
        }

        if (array_key_exists('telemetry_interval_mins', $data)) {
            $sets[] = "telemetry_interval_mins = :telemetry_interval_mins";
            $val = $data['telemetry_interval_mins'];
            $params[':telemetry_interval_mins'] = ($val !== null && $val !== '' && (int)$val > 0) ? (int)$val : null;
        }

        if (array_key_exists('retry_interval_mins', $data)) {
            $sets[] = "retry_interval_mins = :retry_interval_mins";
            $val = $data['retry_interval_mins'];
            $params[':retry_interval_mins'] = ($val !== null && $val !== '' && (int)$val > 0) ? (int)$val : null;
        }

        if (array_key_exists('active_hour_start', $data)) {
            $sets[] = "active_hour_start = :active_hour_start";
            $val = $data['active_hour_start'];
            $params[':active_hour_start'] = ($val !== null && $val !== '' && is_numeric($val)) ? max(0, min(23, (int)$val)) : null;
        }

        if (array_key_exists('active_hour_end', $data)) {
            $sets[] = "active_hour_end = :active_hour_end";
            $val = $data['active_hour_end'];
            $params[':active_hour_end'] = ($val !== null && $val !== '' && is_numeric($val)) ? max(0, min(23, (int)$val)) : null;
        }

        if (array_key_exists('description', $data)) {
            $sets[] = "description = :description";
            $params[':description'] = ($data['description'] !== null && $data['description'] !== '') ? trim((string)$data['description']) : null;
        }

        if (empty($sets)) {
            return false;
        }

        $sets[] = ($driver === 'pgsql') ? "updated_at = CURRENT_TIMESTAMP" : "`updated_at` = CURRENT_TIMESTAMP";

        $setString = implode(', ', $sets);
        $sql = "UPDATE bots SET {$setString} WHERE UPPER(bot_id) = :original_bot_id";

        try {
            $stmt = $this->pdo->prepare($sql);
            $res = $stmt->execute($params);

            // Jei pakeistas bot_id, atnaujiname ir mazguose
            $effectiveBotId = !empty($params[':new_bot_id']) ? $params[':new_bot_id'] : $cleanId;
            if ($res && !empty($params[':new_bot_id'])) {
                $nodeSql = "UPDATE nodes SET bot_id = :new_id WHERE UPPER(bot_id) = :old_id";
                $nStmt = $this->pdo->prepare($nodeSql);
                $nStmt->execute([':new_id' => $params[':new_bot_id'], ':old_id' => $cleanId]);
            }

            // Jei botas išjungtas (enabled = 0), perpriskiriame visus jo mazgus arčiausiems įjungtiems botams
            if ($res && array_key_exists('enabled', $data) && empty($data['enabled'])) {
                $this->reassignNodesFromDisabledBot($effectiveBotId);
            }

            return $res;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Pašalina botą
     */
    public function deleteBot(string $botId): bool
    {
        $cleanId = strtoupper(substr(trim($botId), 0, 32));
        if (empty($cleanId)) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare("DELETE FROM bots WHERE UPPER(bot_id) = :bot_id");
            $res = $stmt->execute([':bot_id' => $cleanId]);
            if ($res) {
                $this->reassignNodesFromDisabledBot($cleanId);
            }
            return $res;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Perpriskiria visus išjungto arba pašalinto boto mazgus arčiausiems aktyviems (enabled = 1) botams pagal GPS.
     */
    public function reassignNodesFromDisabledBot(string $disabledBotId): int
    {
        $cleanId = strtoupper(substr(trim($disabledBotId), 0, 32));
        if ($cleanId === '') {
            return 0;
        }

        try {
            $allBots = $this->getAllBots();
            $enabledBots = array_values(array_filter($allBots, static fn(array $b): bool => !empty($b['enabled']) && strtoupper(trim((string)$b['bot_id'])) !== $cleanId));
            if (empty($enabledBots)) {
                return 0;
            }
            $fallbackBotId = strtoupper(substr(trim((string)$enabledBots[0]['bot_id']), 0, 16));

            $stmt = $this->pdo->prepare("SELECT id, latitude, longitude, last_path FROM nodes WHERE UPPER(bot_id) = :b_id");
            $stmt->execute([':b_id' => $cleanId]);
            $nodes = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (empty($nodes)) {
                return 0;
            }

            $updStmt = $this->pdo->prepare("UPDATE nodes SET bot_id = :new_bot, last_path = :new_path WHERE id = :id");
            $reassigned = 0;
            foreach ($nodes as $n) {
                $lat = ($n['latitude'] !== null) ? (float)$n['latitude'] : 0.0;
                $lon = ($n['longitude'] !== null) ? (float)$n['longitude'] : 0.0;
                $closest = (abs($lat) > 0.0001 || abs($lon) > 0.0001)
                    ? $this->findClosestBot($lat, $lon, true)
                    : null;
                $newBotId = ($closest && !empty($closest['bot_id']))
                    ? strtoupper(substr(trim((string)$closest['bot_id']), 0, 16))
                    : $fallbackBotId;
                $oldPath = ($n['last_path'] !== null) ? strtoupper(trim((string)$n['last_path'])) : null;
                $newPath = ($oldPath === 'FLOOD') ? 'FLOOD' : null;
                if ($updStmt->execute([':new_bot' => $newBotId, ':new_path' => $newPath, ':id' => $n['id']])) {
                    $reassigned++;
                }
            }
            return $reassigned;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Atnaujina boto paskutinio matymo laiką (last_seen_at)
     */
    public function touchBotSeen(string $botId): bool
    {
        $cleanId = strtoupper(substr(trim($botId), 0, 32));
        if (empty($cleanId)) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare("UPDATE bots SET last_seen_at = CURRENT_TIMESTAMP WHERE UPPER(bot_id) = :bot_id");
            return $stmt->execute([':bot_id' => $cleanId]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Patikrina ar botas yra aktyvus / įjungtas (enabled)
     */
    public function isBotEnabled(string $botId): bool
    {
        $cleanId = strtoupper(substr(trim($botId), 0, 32));
        if (empty($cleanId)) {
            return true; // jei bot_id nenurodytas, nelaikome blokuotu
        }

        try {
            $stmt = $this->pdo->prepare("SELECT enabled FROM bots WHERE UPPER(bot_id) = :bot_id LIMIT 1");
            $stmt->execute([':bot_id' => $cleanId]);
            $val = $stmt->fetchColumn();
            if ($val === false) {
                return true; // Jei boto nėra lentelėje, pagal nutylėjimą leidžiame
            }
            return (bool)$val;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Suranda botą, kurio GPS koordinatės yra arčiausiai nurodytų (pagal Haversine atstumą).
     * Jei koordinatės (0, 0) arba botų su koordinatėmis nėra, grąžina null.
     */
    public function findClosestBot(float $latitude, float $longitude, bool $onlyEnabled = true): ?array
    {
        if (abs($latitude) < 0.0001 && abs($longitude) < 0.0001) {
            return null;
        }

        $bots = $this->getAllBots();
        $closestBot = null;
        $minDistance = PHP_FLOAT_MAX;

        foreach ($bots as $bot) {
            if ($onlyEnabled && empty($bot['enabled'])) {
                continue;
            }
            if ($bot['latitude'] === null || $bot['longitude'] === null) {
                continue;
            }
            $bLat = (float)$bot['latitude'];
            $bLon = (float)$bot['longitude'];
            if (abs($bLat) < 0.0001 && abs($bLon) < 0.0001) {
                continue;
            }

            // Haversine formulė (atstumas km)
            $earthRadius = 6371; // km
            $dLat = deg2rad($bLat - $latitude);
            $dLon = deg2rad($bLon - $longitude);
            $a = sin($dLat / 2) * sin($dLat / 2) +
                 cos(deg2rad($latitude)) * cos(deg2rad($bLat)) *
                 sin($dLon / 2) * sin($dLon / 2);
            $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
            $distance = $earthRadius * $c;

            if ($distance < $minDistance) {
                $minDistance = $distance;
                $closestBot = $bot;
            }
        }

        return $closestBot;
    }

    /**
     * Priskiria visus kartotuvus (R), patenkančius į nurodyto spindulio (km) atstumą nuo boto GPS koordinačių,
     * šiam botui. Kartotuvai su pažymėtu „Užrakinti boto priskyrimą“ (is_bot_locked = 1/true) NIEKADA nekeičiami.
     */
    public function assignRepeatersByDistance(
        string $botId,
        float $radiusKm,
        ?float $overrideLat = null,
        ?float $overrideLon = null,
        bool $dryRun = false
    ): array {
        $cleanId = strtoupper(substr(trim($botId), 0, 32));
        if ($cleanId === '') {
            throw new \InvalidArgumentException('Nenurodytas boto identifikatorius (bot_id).');
        }
        if ($radiusKm <= 0 || $radiusKm > 20000) {
            throw new \InvalidArgumentException('Atstumo spindulys (km) turi būti teigiamas skaičius.');
        }

        $bot = $this->getBotById($cleanId);
        $botLat = ($overrideLat !== null) ? $overrideLat : (($bot !== null && $bot['latitude'] !== null && $bot['latitude'] !== '') ? (float)$bot['latitude'] : null);
        $botLon = ($overrideLon !== null) ? $overrideLon : (($bot !== null && $bot['longitude'] !== null && $bot['longitude'] !== '') ? (float)$bot['longitude'] : null);

        if ($botLat === null || $botLon === null || (abs($botLat) < 0.0001 && abs($botLon) < 0.0001)) {
            throw new \InvalidArgumentException("Botui '{$cleanId}' nenustatytos GPS koordinatės (platuma ir ilguma). Pirmiausia įveskite boto koordinates.");
        }

        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $repCond = ($driver === 'pgsql') ? 'is_repeater = true' : 'is_repeater = 1';

        $stmt = $this->pdo->query("
            SELECT id, public_key, node_id, node_name, bot_id, is_bot_locked, last_path, latitude, longitude
            FROM nodes
            WHERE {$repCond}
              AND latitude IS NOT NULL
              AND longitude IS NOT NULL
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $matchedItems = [];
        $toUpdateRows = [];
        $lockedSkippedCount = 0;
        $alreadyAssignedCount = 0;

        foreach ($rows as $row) {
            $nLat = (float)$row['latitude'];
            $nLon = (float)$row['longitude'];
            if (abs($nLat) < 0.0001 && abs($nLon) < 0.0001) {
                continue;
            }

            // Haversine formulė (atstumas km)
            $earthRadius = 6371.0;
            $dLat = deg2rad($nLat - $botLat);
            $dLon = deg2rad($nLon - $botLon);
            $a = sin($dLat / 2) * sin($dLat / 2) +
                 cos(deg2rad($botLat)) * cos(deg2rad($nLat)) *
                 sin($dLon / 2) * sin($dLon / 2);
            $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
            $distanceKm = $earthRadius * $c;

            if ($distanceKm > $radiusKm) {
                continue;
            }

            $isLocked = !empty($row['is_bot_locked']) && $row['is_bot_locked'] !== 'f';
            $oldBotId = strtoupper(trim((string)($row['bot_id'] ?? '')));
            $sameBot = ($oldBotId === $cleanId);

            $status = 'will_assign';
            if ($isLocked) {
                $status = 'locked_skipped';
                $lockedSkippedCount++;
            } elseif ($sameBot) {
                $status = 'already_assigned';
                $alreadyAssignedCount++;
            } else {
                $toUpdateRows[] = $row;
            }

            $matchedItems[] = [
                'id'          => (int)$row['id'],
                'node_id'     => (string)($row['node_id'] ?? ''),
                'node_name'   => (string)($row['node_name'] ?? $row['node_id'] ?? ('#' . $row['id'])),
                'old_bot_id'  => $oldBotId,
                'distance_km' => round($distanceKm, 2),
                'is_locked'   => $isLocked,
                'status'      => $status,
            ];
        }

        usort($matchedItems, static fn(array $x, array $y): int => $x['distance_km'] <=> $y['distance_km']);

        $assignedCount = count($toUpdateRows);
        if (!$dryRun && $assignedCount > 0) {
            $lockGuard = ($driver === 'pgsql')
                ? '(is_bot_locked = false OR is_bot_locked IS NULL)'
                : '(is_bot_locked = 0 OR is_bot_locked IS NULL)';

            $updStmt = $this->pdo->prepare("
                UPDATE nodes
                SET bot_id = :new_bot,
                    last_path = :new_path
                WHERE id = :id
                  AND {$lockGuard}
            ");

            $actuallyUpdated = 0;
            foreach ($toUpdateRows as $r) {
                $oldPath = ($r['last_path'] !== null) ? strtoupper(trim((string)$r['last_path'])) : null;
                $newPath = ($oldPath === 'FLOOD') ? 'FLOOD' : null;
                if ($updStmt->execute([
                    ':new_bot'  => $cleanId,
                    ':new_path' => $newPath,
                    ':id'       => (int)$r['id'],
                ]) && $updStmt->rowCount() > 0) {
                    $actuallyUpdated++;
                }
            }
            $assignedCount = $actuallyUpdated;
        }

        return [
            'bot_id'                 => $cleanId,
            'latitude'               => $botLat,
            'longitude'              => $botLon,
            'radius_km'              => round($radiusKm, 2),
            'dry_run'                => $dryRun,
            'matched_total'          => count($matchedItems),
            'assigned_count'         => $assignedCount,
            'already_assigned_count' => $alreadyAssignedCount,
            'locked_skipped_count'   => $lockedSkippedCount,
            'items'                  => $matchedItems,
        ];
    }

    /**
     * Grąžina visus kartotuvus su galiojančiomis GPS koordinatėmis boto aprėpties žemėlapio modalui
     */
    public function getRepeatersForBotMap(): array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $repCond = ($driver === 'pgsql') ? 'is_repeater = true' : 'is_repeater = 1';
        $updCol = ($driver === 'pgsql') ? '"update"' : '`update`';

        try {
            $stmt = $this->pdo->query("
                SELECT
                    id,
                    public_key,
                    node_id,
                    node_name,
                    bot_id,
                    is_bot_locked,
                    {$updCol} AS is_monitored,
                    latitude,
                    longitude,
                    telemetry_updated_at,
                    last_seen_at
                FROM nodes
                WHERE {$repCond}
                  AND latitude IS NOT NULL
                  AND longitude IS NOT NULL
                ORDER BY node_name ASC, id ASC
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $out = [];
            foreach ($rows as $r) {
                $lat = (float)$r['latitude'];
                $lon = (float)$r['longitude'];
                if (abs($lat) < 0.0001 && abs($lon) < 0.0001) {
                    continue;
                }
                $pubKey = (string)($r['public_key'] ?? '');
                $nodeId = strtoupper(trim((string)($r['node_id'] ?? '')));
                if ($nodeId === '' && strlen($pubKey) >= 4) {
                    $nodeId = strtoupper(substr($pubKey, 0, 4));
                }
                $code2b = strlen($pubKey) >= 4 ? strtoupper(substr($pubKey, 0, 4)) : strtoupper(substr($nodeId, 0, 4));

                $out[] = [
                    'id'                   => (int)$r['id'],
                    'public_key'           => $pubKey,
                    'node_id'              => $nodeId,
                    'code_2b'              => $code2b,
                    'node_name'            => (string)($r['node_name'] ?? $nodeId ?? ('#' . $r['id'])),
                    'bot_id'               => strtoupper(trim((string)($r['bot_id'] ?? ''))),
                    'is_bot_locked'        => !empty($r['is_bot_locked']) && $r['is_bot_locked'] !== 'f',
                    'is_monitored'         => !empty($r['is_monitored']) && $r['is_monitored'] !== 'f',
                    'latitude'             => $lat,
                    'longitude'            => $lon,
                    'telemetry_updated_at' => $r['telemetry_updated_at'] ?: null,
                    'last_seen_at'         => $r['last_seen_at'] ?: null,
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
