<?php
declare(strict_types=1);
namespace App;

/** Durable generation state. Only CLI workers claim and execute jobs. */
final class GenerationJobs
{
    private \PDO $db;

    public function __construct() { $this->db = Db::conn(); }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function transaction(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function submit(array $input): array
    {
        $id = $input['request_id'] ?? null;
        $chat = $input['chat_id'] ?? null;
        if (!is_string($id) || !is_string($chat)) throw new ApiException('生成任务参数无效。', 422);
        StreamCancellation::validateId($id);
        $repo = new ChatRepository();
        $repo->ensure($chat);
        $owner = Auth::userId();
        return $this->transaction(function () use ($id, $chat, $owner, $input, $repo): array {
            $existing = $this->query('SELECT * FROM generation_jobs WHERE request_id=?', [$id])->fetch();
            if ($existing) {
                if ($existing['chat_id'] !== $chat) throw new ApiException('任务 ID 已使用。', 409);
                return self::publicJob($existing);
            }
            $count = $this->query("SELECT count(*) FROM generation_jobs j JOIN chats c ON c.id=j.chat_id
                WHERE c.user_id=? AND j.status IN ('queued','running')", [$owner])->fetchColumn();
            if ((int) $count >= 2) throw new ApiException('已有两个任务在排队或生成。', 409);
            $prepared = ChatSubmission::prepareInput($input, $repo, insideTransaction: true);
            $this->query("DELETE FROM generation_events WHERE kind<>'tool' AND request_id IN (SELECT request_id FROM generation_jobs WHERE chat_id=?)", [$chat]);
            $this->query("INSERT INTO generation_jobs (request_id,chat_id,message_id,model,reasoning_effort,status)
                VALUES (?,?,?,?,?,'queued')", [$id, $chat, $prepared['message_id'], $prepared['model'], $prepared['reasoning_effort']]);
            return self::publicJob($this->query('SELECT * FROM generation_jobs WHERE request_id=?', [$id])->fetch());
        });
    }

    public static function busy(string $chat, ?string $except = null): bool
    {
        $jobs = new self();
        return (bool) $jobs->query("SELECT 1 FROM generation_jobs WHERE chat_id=?
            AND status IN ('queued','running') AND request_id<>?", [$chat, $except ?? ''])->fetchColumn();
    }

    private static function publicJob(array $row): array
    {
        return [
            'request_id'=>$row['request_id'], 'chat_id'=>$row['chat_id'], 'message_id'=>(int) $row['message_id'],
            'status'=>$row['status'], 'stopping'=>(bool) $row['stop_requested'], 'error'=>$row['error'], 'saved'=>(bool) $row['saved'],
        ];
    }

    public function latest(): array
    {
        $result = [];
        $rows = $this->query('SELECT j.* FROM chats c JOIN generation_jobs j ON j.chat_id=c.id
            WHERE c.user_id=? AND j.request_id=(SELECT request_id FROM generation_jobs WHERE chat_id=c.id ORDER BY message_id DESC LIMIT 1)', [Auth::userId()]);
        foreach ($rows as $row) $result[$row['chat_id']] = self::publicJob($row);
        return $result;
    }

    private function owned(string $chat, string $id): array
    {
        StreamCancellation::validateId($id);
        $row = $this->query('SELECT j.* FROM generation_jobs j JOIN chats c ON c.id=j.chat_id
            WHERE c.user_id=? AND j.chat_id=? AND j.request_id=?', [Auth::userId(), $chat, $id])->fetch();
        if (!$row) throw new ApiException('生成任务不存在。', 404);
        return $row;
    }

    public function read(string $chat, string $id, int $after): array
    {
        $job = $this->owned($chat, $id);
        $events = [];
        foreach ($this->query('SELECT seq,kind,payload FROM generation_events WHERE request_id=? AND seq>? ORDER BY seq LIMIT 100', [$id, $after]) as $row) {
            $events[] = ['seq'=>(int) $row['seq'], 'kind'=>$row['kind'], 'data'=>json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR)];
        }
        return ['job'=>self::publicJob($job), 'events'=>$events];
    }

    public function toolHistory(string $chat): array
    {
        (new ChatRepository())->ensure($chat);
        $rows = $this->query("SELECT j.message_id,j.status,e.payload FROM generation_jobs j
            JOIN generation_events e ON e.request_id=j.request_id AND e.kind='tool'
            WHERE j.chat_id=? ORDER BY j.message_id,e.seq", [$chat]);
        $history = [];
        foreach ($rows as $row) {
            $event = json_decode($row['payload'], true);
            if (!is_string($event['id'] ?? null) || !is_string($event['name'] ?? null)) continue;
            $status = $event['status'] ?? '';
            if (!in_array($status, ['running','done','error'], true)) continue;
            if ($status === 'running' && $row['status'] !== 'running') $status = 'interrupted';
            $history[$row['message_id']][$event['id']] = ['id'=>$event['id'],'name'=>$event['name'],'status'=>$status];
        }
        return array_map('array_values', $history);
    }

    public function stop(string $chat, string $id): void
    {
        $this->transaction(function () use ($chat, $id): void {
            $row = $this->owned($chat, $id);
            if ($row['status'] === 'queued') {
                $this->query("UPDATE generation_jobs SET status='stopped' WHERE request_id=?", [$id]);
            } elseif ($row['status'] === 'running') {
                $this->query('UPDATE generation_jobs SET stop_requested=1 WHERE request_id=?', [$id]);
            }
        });
    }

    public function claim(int $slot): ?array
    {
        if (!$this->query("SELECT 1 FROM generation_jobs WHERE status='queued' LIMIT 1")->fetchColumn()) return null;
        return $this->transaction(function () use ($slot): ?array {
            $row = $this->query("SELECT j.*,c.user_id FROM generation_jobs j JOIN chats c ON c.id=j.chat_id
                WHERE j.status='queued' ORDER BY j.message_id LIMIT 1")->fetch();
            if (!$row) return null;
            $this->query("UPDATE generation_jobs SET status='running',slot=? WHERE request_id=?", [$slot, $row['request_id']]);
            return $row;
        });
    }

    public function shouldStop(string $id): bool
    {
        return !(bool) $this->query("SELECT 1 FROM generation_jobs WHERE request_id=? AND status='running' AND stop_requested=0", [$id])->fetchColumn();
    }

    public function append(string $id, array $events): void
    {
        if (!$events) return;
        $this->transaction(function () use ($id, $events): void {
            foreach ($events as [$kind, $data]) {
                $this->query('INSERT INTO generation_events(request_id,kind,payload) VALUES(?,?,?)',
                    [$id, $kind, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
            }
        });
    }

    public function finish(array $job, string $status, string $answer, ?string $error = null): void
    {
        $this->transaction(function () use ($job, $status, $answer, $error): void {
            $id = $job['request_id'];
            $running = $this->query("SELECT stop_requested FROM generation_jobs WHERE request_id=? AND status='running'", [$id])->fetch();
            if (!$running) throw new \LogicException('Task is no longer running.');
            if ($status === 'completed' && $running['stop_requested']) $status = 'stopped';
            $saved = AssistantReply::save(new ChatRepository(), $job['chat_id'], $id, $answer, insideTransaction: true);
            $this->query('UPDATE generation_jobs SET status=?,saved=?,error=?,slot=NULL,stop_requested=0 WHERE request_id=?',
                [$status, (int) $saved, $error, $id]);
        });
    }

    public function recover(int $slot): void
    {
        // Caller holds the slot lock, so no worker can still be writing this run.
        $this->query("UPDATE generation_jobs SET status='interrupted',slot=NULL,stop_requested=0,error=? WHERE slot=? AND status='running'",
            ['后台进程中断。请重新发送消息。', $slot]);
    }
}
