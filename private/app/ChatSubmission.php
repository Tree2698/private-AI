<?php
declare(strict_types=1);
namespace App;

/** Shared validation and message persistence for streaming and legacy endpoints. */
final class ChatSubmission
{
    public static function prepare(array $data, ChatRepository $repo): array
    {
        $prepared=self::prepareInput($data,$repo);
        $context=(new ContextManager($repo,new RelayClient()))->build($prepared['chat_id'],$prepared['model'],$prepared['message_id']);
        $prepared['messages']=$context['messages'];
        return $prepared;
    }

    /** Validate and persist before opening the response stream. */
    public static function prepareInput(array $data, ChatRepository $repo,?string $requestId=null,bool $insideTransaction=false): array
    {
        foreach (['chat_id','text','model'] as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) throw new ApiException('消息参数格式无效。',422);
        }
        $chatId = (string) ($data['chat_id'] ?? '');
        $repo->ensure($chatId);
        $text = trim((string) ($data['text'] ?? ''));
        $model = (string) ($data['model'] ?? '');
        $ids = $data['file_ids'] ?? [];
        if (!is_array($ids) || count($ids) > (int) Config::get('max_attachments_per_message', 15)) {
            throw new ApiException('单条消息附件数量超过限制。');
        }
        if ($text === '' && !$ids) throw new ApiException('请输入问题，或添加一个附件。');
        if (mb_strlen($text) > 8000) throw new ApiException('单条消息请控制在 8000 字以内。');
        $owner = Auth::userId();
        $credentials = (new AccountRepository())->credentials($owner);
        if (!ModelCatalog::allows($owner, $credentials['model_catalog_revision'], $model)) {
            throw new ApiException('选中的模型不在当前账号的模型列表中，请刷新后重新选择。', 422);
        }
        $reasoningEffort = ReasoningEffort::resolve($data['reasoning_effort'] ?? null);
        if($requestId!==null)StreamCancellation::validateId($requestId);
        $db=Db::conn();if(!$insideTransaction)$db->exec('BEGIN IMMEDIATE');$registered=false;
        try {
            $repo->ensure($chatId);
            if (AccountStorage::busy($chatId)) throw new ApiException('此会话正在生成，请等待完成或先停止。',409);
            $files=$repo->attachmentsFor($chatId,$ids,true);
            $messageId=$repo->addMessage($chatId,'user',$text);
            $repo->attachToMessage($messageId,$files);
            if($requestId!==null){StreamCancellation::begin($chatId,$requestId);$registered=true;}
            if(!$insideTransaction)$db->exec('COMMIT');
        } catch (\Throwable $e) {
            if($registered)StreamCancellation::clear($chatId,$requestId);
            if(!$insideTransaction)$db->exec('ROLLBACK');
            throw $e;
        }
        return [
            'chat_id' => $chatId,
            'model' => $model,
            'reasoning_effort' => $reasoningEffort,
            'message_id' => $messageId,
        ];
    }
}
