<?php
declare(strict_types=1);
namespace Kienzlefon;

/** A committed intent always precedes transmission. No code replays POST from this journal. */
final class RoutingJournal
{
    private \PDO $db;
    public function __construct(string $path)
    {
        if ($path !== ':memory:') {
            if (is_link($path) || !is_dir(dirname($path)) || is_link(dirname($path))) throw new ControlError('state_unavailable');
            foreach ([$path,$path.'-wal',$path.'-shm',$path.'-journal'] as $file) if (is_link($file)) throw new ControlError('state_unavailable');
        }
        $mask=umask(0077);
        try {
            $this->db=new \PDO('sqlite:'.$path,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
            $this->db->exec('PRAGMA busy_timeout=25');
            $appId=(int)$this->db->query('PRAGMA application_id')->fetchColumn();
            $tables=(int)$this->db->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn();
            if (($appId!==0 && $appId!==1262899794) || ($appId===0 && $tables!==0)) throw new ControlError('state_unavailable');
            if ($path!==':memory:' && !chmod($path,0600)) throw new ControlError('state_unavailable');
            if ($appId===0) $this->db->exec('PRAGMA application_id=1262899794');
            $this->db->exec('PRAGMA busy_timeout=25; PRAGMA synchronous=FULL; CREATE TABLE IF NOT EXISTS routing_requests (id TEXT PRIMARY KEY, command TEXT NOT NULL, job TEXT NOT NULL, terminal INTEGER NOT NULL, updated REAL NOT NULL)');
            $this->db->exec('CREATE TABLE IF NOT EXISTS call_requests (
                pbx TEXT, id TEXT, client TEXT, extension TEXT, operation TEXT, signature TEXT,
                result TEXT, created INTEGER, done INTEGER DEFAULT 0, PRIMARY KEY(pbx,id))');
            $this->db->exec('CREATE TABLE IF NOT EXISTS phone_selections (
                owner TEXT PRIMARY KEY, selection TEXT NOT NULL, session TEXT NOT NULL,
                extension TEXT NOT NULL, instance TEXT NOT NULL)');
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                if (!in_array('paired_pbx', $this->db->query('PRAGMA table_info(routing_requests)')->fetchAll(\PDO::FETCH_COLUMN, 1), true)) {
                    $this->db->exec('ALTER TABLE routing_requests ADD COLUMN paired_pbx TEXT');
                }
                if (!in_array('installation_id', $this->db->query('PRAGMA table_info(routing_requests)')->fetchAll(\PDO::FETCH_COLUMN, 1), true)) {
                    $this->db->exec('ALTER TABLE routing_requests ADD COLUMN installation_id TEXT');
                }
                $this->db->exec('COMMIT');
            } catch (\Throwable $error) {
                $this->db->exec('ROLLBACK');
                throw $error;
            }
        } finally { umask($mask); }
    }
    public function get(string $id): ?array
    {
        $q=$this->db->prepare('SELECT command,job,paired_pbx,installation_id FROM routing_requests WHERE id=?'); $q->execute([$id]); $r=$q->fetch(\PDO::FETCH_ASSOC);
        return $r ? ['paired_pbx'=>$r['paired_pbx'],'installation_id'=>$r['installation_id'],'command'=>json_decode($r['command'],true,32,JSON_THROW_ON_ERROR),'job'=>json_decode($r['job'],true,32,JSON_THROW_ON_ERROR)] : null;
    }

    public function selection(string $owner): ?array
    {
        $q = $this->db->prepare('SELECT selection,session,extension,instance FROM phone_selections WHERE owner=?');
        $q->execute([$owner]);
        return $q->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** A slow PBX probe cannot overwrite a more recent selection or logout. */
    public function selectPhone(string $owner, ?string $previous, string $key, string $session, string $extension, string $instance): void
    {
        if ($previous === null) {
            $q = $this->db->prepare('INSERT OR IGNORE INTO phone_selections (selection,session,extension,instance,owner) VALUES(?,?,?,?,?)');
            $q->execute([$key,$session,$extension,$instance,$owner]);
        } else {
            $q = $this->db->prepare('UPDATE phone_selections SET selection=?,session=?,extension=?,instance=? WHERE owner=? AND selection=?');
            $q->execute([$key,$session,$extension,$instance,$owner,$previous]);
        }
        if (!$q->rowCount()) throw new ControlError('selection_changed');
    }

    public function forgetPhone(string $owner, string $key): void
    {
        $this->db->prepare('DELETE FROM phone_selections WHERE owner=? AND selection=?')->execute([$owner,$key]);
    }
    public function insert(array $command,array $job,float $now,string $pairedPbx,string $installation): void
    {
        $q=$this->db->prepare('INSERT INTO routing_requests (id,command,job,terminal,updated,paired_pbx,installation_id) VALUES (?,?,?,0,?,?,?)');
        $q->execute([$command['request_id'],json_encode($command,JSON_THROW_ON_ERROR),json_encode($job,JSON_THROW_ON_ERROR),$now,$pairedPbx,$installation]);
    }
    public function update(array $job,float $now): void
    {
        // A late/invalid upstream reply cannot undo a confirmed result.
        $q=$this->db->prepare('UPDATE routing_requests SET job=?,terminal=?,updated=? WHERE id=? AND terminal=0');
        $q->execute([json_encode($job,JSON_THROW_ON_ERROR),(int)self::terminal($job),$now,$job['request_id']]);
    }
    public function prune(float $now): void
    {
        $q=$this->db->prepare('DELETE FROM routing_requests WHERE updated<?'); $q->execute([$now-604800]);
        $this->db->prepare('DELETE FROM call_requests WHERE created<?')->execute([$now-604800]);
    }
    /** Keep identifiers and a keyed fingerprint only. Never persist phone numbers or replay a POST. */
    public function reserveCall(string $pbx, string $client, string $extension, string $id, string $operation, string $signature): ?array
    {
        $q = $this->db->prepare('INSERT OR IGNORE INTO call_requests (pbx,id,client,extension,operation,signature,created) VALUES(?,?,?,?,?,?,?)');
        $q->execute([$pbx,$id,$client,$extension,$operation,$signature,time()]);
        if ($q->rowCount()) return null;
        $q = $this->db->prepare('SELECT * FROM call_requests WHERE pbx=? AND id=?');
        $q->execute([$pbx,$id]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        if (!$row || $row['client'] !== $client || $row['extension'] !== $extension || !hash_equals($row['signature'], $signature)) {
            throw new ControlError('request_id_conflict');
        }
        return $row['result'] === null ? [] : json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
    }

    public function recordCall(string $pbx, string $id, array $result, bool $done): void
    {
        $q = $this->db->prepare('UPDATE call_requests SET result=?, done=? WHERE pbx=? AND id=? AND done=0');
        $q->execute([json_encode($result, JSON_THROW_ON_ERROR),(int)$done,$pbx,$id]);
    }

    public function openCalls(string $pbx, string $client, string $extension): array
    {
        $q = $this->db->prepare('SELECT id, operation, result, created FROM call_requests
            WHERE pbx=? AND client=? AND extension=? AND done=0 ORDER BY created DESC LIMIT 50');
        $q->execute([$pbx,$client,$extension]);
        return $q->fetchAll(\PDO::FETCH_ASSOC);
    }
    public static function terminal(array $job): bool { return in_array($job['state'],['applied','rejected','expired'],true); }
}
