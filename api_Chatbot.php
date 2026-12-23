<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
require __DIR__ . '/includes/chatbot_expression.php';
require __DIR__ . '/includes/chatbot_search.php';

function chatbot_api_result(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    chatbot_api_result(405, ['ok'=>false, 'error'=>'Method not allowed']);
    exit;
}
try {
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if ($raw === false || strlen($raw) > 16384) throw new InvalidArgumentException();
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input)) throw new InvalidArgumentException();
    if (($input['op'] ?? '') === 'characters') {
        require __DIR__ . '/../CarrotHome/config/database.php';
        $rows = $pdo->query("SELECT c.code,c.name,c.sex,i.path FROM chatbot_character c
            JOIN chatbot_character_image i ON i.character_code=c.code AND i.emotion_code='default' ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);
        chatbot_api_result(200,['ok'=>true,'characters'=>$rows]); exit;
    }
    $characterCode = $input['character_code'] ?? 'hai_yen';
    if (!is_string($characterCode) || !preg_match('/^[a-z0-9_]{1,64}$/D',$characterCode)) throw new InvalidArgumentException();
    $previousEmotion = $input['previous_emotion'] ?? '';
    if (!is_string($previousEmotion) || !preg_match('/^[a-z0-9_]{0,64}$/D',$previousEmotion)) throw new InvalidArgumentException();
    $lang = $input['lang'] ?? '';
    $key = $input['key'] ?? '';
    $sexUser = $input['sex_user'] ?? null;
    $sexCharacter = $input['sex_character'] ?? null;
    $parent = $input['parent'] ?? 0;
    // Public Android API: do not allow a client to loosen the release content policy.
    $minLevel = 4;
    if (!is_string($lang) || !is_string($key)
        || !in_array($sexUser, [0,1,'0','1'], true)
        || !in_array($sexCharacter, [0,1,'0','1'], true)
        || !(is_int($parent) && $parent >= 0)) throw new InvalidArgumentException();
    $lang = strtolower(trim($lang));
    if (!preg_match('/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?$/D', $lang)
        || mb_strlen($key, 'UTF-8') > 500) throw new InvalidArgumentException();
    if (class_exists('Normalizer')) $key = Normalizer::normalize($key);
    $originalKey = trim($key);
    $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $key)), 'UTF-8');
    if ($key === '') throw new InvalidArgumentException();
} catch (Throwable $e) {
    chatbot_api_result(400, ['ok'=>false,'error'=>'Invalid request']);
    exit;
}
try {
    require __DIR__ . '/../CarrotHome/config/database.php';
    if (!$pdo instanceof PDO) throw new RuntimeException();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $characterStmt=$pdo->prepare('SELECT code FROM chatbot_character WHERE code=? AND sex=?');
    $characterStmt->execute([$characterCode,(int)$sexCharacter]);
    $characterValid=(bool)$characterStmt->fetchColumn();
    $match=chatbot_match_answer($pdo,$lang,$key,(int)$sexUser,(int)$sexCharacter,$parent,$minLevel);
    $answer=null;
    if ($match) {
        $stmt=$pdo->prepare("SELECT a.id,a.message,a.limit_level,e.code emotion_code
            FROM chatbot_answer a LEFT JOIN chatbot_answer_emotion ae ON ae.answer_id=a.id
            LEFT JOIN chatbot_emotion e ON e.code=ae.emotion_code WHERE a.id=? AND TRIM(a.message)<>'' AND a.limit_level BETWEEN ? AND 4");
        $stmt->execute([$match['id'],$minLevel]);
        $answer=$stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$answer) {
        // If the catalog has an answer that falls below the selected restriction threshold or remains unclassified,
        // do not add the question to the unanswered queue.
        if (chatbot_match_answer($pdo,$lang,$key,(int)$sexUser,(int)$sexCharacter,$parent,null)) {
            chatbot_api_result(200,['ok'=>true,'answer'=>null,'restricted'=>true,'unanswered_recorded'=>false]); exit;
        }
        $recorded=false;
        try {
            // Do not store names, device IDs, IPs, or the complete chat history.
            if ($parent>0) {
                $p=$pdo->prepare("SELECT id FROM chatbot_answer WHERE id=? AND lang=? AND TRIM(message)<>''");
                $p->execute([$parent,$lang]);if(!$p->fetchColumn())$parent=0;
            }
            $log=$pdo->prepare("INSERT INTO chatbot_unanswered(lang,keyword,keyword_normalized,sex_user,sex_character,parent_id)
                VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE hits=hits+1,last_seen=CURRENT_TIMESTAMP,
                state='pending',resolved_answer_id=NULL,resolved_at=NULL");
            $log->execute([$lang,$originalKey,$key,(int)$sexUser,(int)$sexCharacter,$parent]);
            $recorded=true;
        } catch (Throwable $error) {
            error_log('Chatbot unanswered: '.get_class($error).' '.$error->getCode());
        }
        chatbot_api_result(200, ['ok'=>true,'answer'=>null,'unanswered_recorded'=>$recorded]);
    } else {
        $expression=['code'=>$answer['emotion_code'],'path'=>null,'source'=>$answer['emotion_code']!==null?'assigned':'automatic'];
        if ($characterValid) {
            $imageStmt=$pdo->prepare('SELECT emotion_code,path FROM chatbot_character_image WHERE character_code=?');
            $imageStmt->execute([$characterCode]);
            $images=$imageStmt->fetchAll(PDO::FETCH_KEY_PAIR);
            $expression=chatbot_choose_expression($images,$answer['emotion_code'],(string)$answer['message'],$previousEmotion);
        }
        chatbot_api_result(200, ['ok'=>true,'answer'=>[
            'id'=>(int)$answer['id'], 'message'=>(string)$answer['message'], 'limit_level'=>(int)$answer['limit_level'],
            'match_type'=>$match['match_type'], 'match_score'=>$match['match_score'],
            // Keep the derived face alias for existing APKs; no legacy DB field is used.
            'face'=>$expression['code'] !== null && $expression['code'] !== 'default' ? 'hai_yen_'.$expression['code'] : null,
            'emotion_code'=>$expression['code'], 'assigned_emotion_code'=>$answer['emotion_code'],
            'emotion_source'=>$expression['source'], 'image'=>$expression['path']
        ]]);
    }
} catch (Throwable $e) {
    chatbot_api_result(503, ['ok'=>false,'error'=>'Chatbot temporarily unavailable']);
}
