<?php
// Loaded by the authenticated chatbot route before any HTML is sent.
if (empty($_SESSION['admin_user']) || empty($_SESSION['chatbot_token'])
    || !hash_equals($_SESSION['chatbot_token'], $_SERVER['HTTP_X_CHATBOT_TOKEN'] ?? '')) {
    http_response_code(403);
    exit;
}
session_write_close();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/chatbot_search.php';

function chatbot_query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt;
}

function chatbot_key(string $key): string
{
    if (class_exists('Normalizer')) {
        $key = Normalizer::normalize($key);
    }
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $key)), 'UTF-8');
}

function chatbot_fields(array $item): array
{
    $fields = [];
    foreach (['sex_user', 'sex_character', 'limit_level', 'func', 'status'] as $name) {
        $value = $item[$name === 'limit_level' ? 'limit' : $name] ?? null;
        if ($value !== null && !is_scalar($value)) {
            throw new InvalidArgumentException("Giá trị $name không hợp lệ.");
        }
        $fields[$name] = $value === '' ? null : $value;
    }
    foreach (['sex_user', 'sex_character', 'limit_level'] as $name) {
        $v = $fields[$name];
        if ($v !== null && (!ctype_digit((string)$v) || (int)$v > 255)) {
            throw new InvalidArgumentException("Mã $name không hợp lệ.");
        }
    }
    $fields['status'] ??= 'passed';
    return $fields;
}

function chatbot_import(PDO $db, string $lang, array $items): array
{
    if (!$items || count($items) > 500) {
        throw new InvalidArgumentException('Mỗi lô cần từ 1 đến 500 bản ghi.');
    }
    $rows = $questions = [];
    foreach ($items as $i => $item) {
        foreach (['key','msg','lang','pater','date_create'] as $name) {
            if (isset($item[$name]) && !is_scalar($item[$name])) {
                throw new InvalidArgumentException("Trường $name không hợp lệ ở dòng " . ($i + 1) . ' trong lô.');
            }
        }
        $source = $item['id_import'] ?? $item['id'] ?? '';
        if (!is_array($item) || !is_scalar($source) || trim((string)$source) === '') {
            throw new InvalidArgumentException('Thiếu ID nguồn ở dòng ' . ($i + 1) . ' trong lô.');
        }
        $rows[(string)$source] ??= $item;
    }
    // Skip earlier batches before inserting questions, including records edited in admin.
    $marks = implode(',', array_fill(0, count($rows), '?'));
    $existing = chatbot_query($db, "SELECT import_id FROM chatbot_answer WHERE lang=? AND import_id IN ($marks)",
        [$lang, ...array_keys($rows)]);
    foreach ($existing as $row) {
        unset($rows[$row['import_id']]);
    }
    if (!$rows) {
        return ['added' => 0];
    }

    $values = $args = [];
    foreach ($rows as $item) {
        $key = (string)($item['key'] ?? '');
        $norm = chatbot_key($key);
        if (!isset($questions[$norm])) {
            $questions[$norm] = $key;
            $values[] = '(?,?,?)';
            array_push($args, $lang, $key, $norm);
        }
    }
    chatbot_query($db, 'INSERT INTO chatbot_question(lang,keyword,keyword_normalized) VALUES '
        . implode(',', $values) . ' ON DUPLICATE KEY UPDATE id=id', $args);
    $marks = implode(',', array_fill(0, count($questions), '?'));
    $ids = chatbot_query($db, "SELECT keyword_normalized,id FROM chatbot_question WHERE lang=? AND keyword_normalized IN ($marks)",
        [$lang, ...array_keys($questions)])->fetchAll(PDO::FETCH_KEY_PAIR);

    $values = $args = [];
    foreach ($rows as $source => $item) {
        $norm = chatbot_key((string)($item['key'] ?? ''));
        $message = (string)($item['msg'] ?? '');
        $parent = (string)($item['pater'] ?? '');
        $fields = chatbot_fields($item);
        // Reject a wrong-language import instead of making an unusable approval queue.
        if (!empty($item['lang']) && strtolower((string)$item['lang']) !== $lang) {
            throw new InvalidArgumentException('File có mã ngôn ngữ khác với ngôn ngữ đang chọn.');
        }
        if ($norm === '' || trim($message) === '' || $parent === (string)$source) {
            $fields['status'] = 'reserve';
        }
        $created = !empty($item['date_create']) ? strtotime($item['date_create']) : false;
        // Preserve source metadata except retired display fields.
        unset($item['face'], $item['action'], $item['color'], $item['icon']);
        $data = [$ids[$norm], $lang, $source, $parent === '' ? null : $parent, $message,
            ...array_values($fields), $item['user']['id'] ?? null,
            json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            date('Y-m-d H:i:s', $created === false ? time() : $created)];
        $values[] = '(' . implode(',', array_fill(0, count($data), '?')) . ')';
        array_push($args, ...$data);
    }
    $columns = implode(',', array_keys($fields));
    $insert = chatbot_query($db, "INSERT INTO chatbot_answer
        (question_id,lang,import_id,parent_import_id,message,$columns,user_id,metadata,created_at)
        VALUES " . implode(',', $values) . ' ON DUPLICATE KEY UPDATE id=id', $args);
    $added = $insert->rowCount();
    foreach ($rows as $source => $item) {
        $code = $item['emotion_code'] ?? '';
        if (is_string($code) && $code !== '') {
            chatbot_query($db, 'INSERT INTO chatbot_answer_emotion(answer_id,emotion_code)
                SELECT a.id,e.code FROM chatbot_answer a JOIN chatbot_emotion e ON e.code=?
                WHERE a.lang=? AND a.import_id=? ON DUPLICATE KEY UPDATE answer_id=answer_id',
                [$code,$lang,$source]);
        }
    }
    return ['added' => $added];
}

function chatbot_link(PDO $db, string $lang): array
{
    // Validate the graph before connecting parents that appeared later in the file.
    $edges = chatbot_query($db, 'SELECT a.id, p.id FROM chatbot_answer a
        JOIN chatbot_answer p ON p.lang=a.lang AND p.import_id=a.parent_import_id
        WHERE a.lang=?', [$lang])->fetchAll(PDO::FETCH_KEY_PAIR);
    $done = $cycles = [];
    foreach ($edges as $start => $parent) {
        $path = [];
        $id = $start;
        while (isset($edges[$id]) && !isset($done[$id])) {
            $path[$id] = $done[$id] = true;
            $id = $edges[$id];
        }
        if (isset($path[$id])) {
            $first = $id;
            do {
                $cycles[] = (int)$id;
                $id = $edges[$id];
            } while ($id != $first);
        }
    }
    $exclude = $cycles ? ' AND a.id NOT IN (' . implode(',', $cycles) . ')' : '';
    chatbot_query($db, "UPDATE chatbot_answer a JOIN chatbot_answer p
        ON p.lang=a.lang AND p.import_id=a.parent_import_id
        SET a.parent_id=p.id WHERE a.lang=? AND a.parent_id IS NULL $exclude", [$lang]);
    return chatbot_query($db, "SELECT COUNT(*) total, COUNT(parent_id) linked,
        SUM(parent_import_id IS NOT NULL AND parent_id IS NULL) unresolved,
        SUM(status <> 'passed') pending FROM chatbot_answer WHERE lang=?", [$lang])->fetch();
}



function chatbot_character_save(PDO $db, array $item): array {
    $code = trim((string)($item['code'] ?? ''));
    $name = trim((string)($item['name'] ?? ''));
    $sex = $item['sex'] ?? '';
    if (!preg_match('/^[a-z0-9_]{1,64}$/D',$code) || $name === '' || mb_strlen($name,'UTF-8')>120
        || !in_array($sex,[0,1,'0','1'],true)) throw new InvalidArgumentException('Kiểm tra mã, tên và giới tính.');
    if (!empty($item['editing'])) {
        chatbot_query($db,'UPDATE chatbot_character SET name=?,sex=? WHERE code=?',[$name,$sex,$code]);
    } else {
        if (chatbot_query($db,'SELECT 1 FROM chatbot_character WHERE code=?',[$code])->fetchColumn()) throw new InvalidArgumentException('Mã nhân vật đã tồn tại.');
        chatbot_query($db,'INSERT INTO chatbot_character(code,name,sex) VALUES(?,?,?)',[$code,$name,$sex]);
    }
    return ['code'=>$code];
}
function chatbot_character_upload(PDO $db,array $item): array {
    $character=(string)($item['character_code'] ?? '');
    $emotion=(string)($item['emotion_code'] ?? '');
    $encoded=$item['image'] ?? '';
    if (!preg_match('/^[a-z0-9_]{1,64}$/D',$character) || !preg_match('/^[a-z0-9_]{1,64}$/D',$emotion)
        || !is_string($encoded) || strlen($encoded)>5600000) throw new InvalidArgumentException('Ảnh tối đa 4 MB.');
    if (!chatbot_query($db,'SELECT 1 FROM chatbot_character WHERE code=?',[$character])->fetchColumn()
        || !chatbot_query($db,'SELECT 1 FROM chatbot_emotion WHERE code=?',[$emotion])->fetchColumn()) throw new InvalidArgumentException('Nhân vật hoặc biểu cảm không tồn tại.');
    $bytes=base64_decode($encoded,true);
    $info=$bytes===false ? false : @getimagesizefromstring($bytes);
    $exts=[IMAGETYPE_PNG=>'png',IMAGETYPE_JPEG=>'jpg',IMAGETYPE_WEBP=>'webp'];
    if (!$info || !isset($exts[$info[2]]) || strlen($bytes)>4194304 || $info[0]>4096 || $info[1]>4096)
        throw new InvalidArgumentException('Chỉ nhận PNG, JPG, WEBP tối đa 4 MB và 4096×4096.');
    // Only fixed image extensions and randomized paths under the dedicated media directory.
    // Re-encode when GD is available; otherwise retain the validated original image bytes.
    $dir=dirname(__DIR__).'/media/chatbot/'.$character;
    if (!is_dir($dir) && !mkdir($dir,0755,true)) throw new RuntimeException('Cannot create media');
    $suffix=bin2hex(random_bytes(12));
    if (function_exists('imagecreatefromstring')) {
        $image=@imagecreatefromstring($bytes);
        if (!$image) throw new InvalidArgumentException('Ảnh không đọc được.');
        $file=$emotion.'_'.$suffix.'.png';
        imagealphablending($image,false); imagesavealpha($image,true);
        $ok=imagepng($image,$dir.'/'.$file,6); imagedestroy($image);
    } else {
        $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $mimes=[IMAGETYPE_PNG=>'image/png',IMAGETYPE_JPEG=>'image/jpeg',IMAGETYPE_WEBP=>'image/webp'];
        if ($mime!==$mimes[$info[2]]) throw new InvalidArgumentException('Định dạng ảnh không hợp lệ.');
        $file=$emotion.'_'.$suffix.'.'.$exts[$info[2]];
        $ok=file_put_contents($dir.'/'.$file,$bytes,LOCK_EX)===strlen($bytes);
    }
    if (!$ok) throw new RuntimeException('Cannot write image');
    $path='media/chatbot/'.$character.'/'.$file;
    chatbot_query($db,'INSERT INTO chatbot_character_image(character_code,emotion_code,path) VALUES(?,?,?)
        ON DUPLICATE KEY UPDATE path=VALUES(path)',[$character,$emotion,$path]);
    return ['path'=>$path];
}
function chatbot_emotion_save(PDO $db, array $item): array
{
    $code = trim((string)($item['code'] ?? ''));
    $name = trim((string)($item['name'] ?? ''));
    if (!preg_match('/^[a-z0-9_]{1,64}$/D', $code) || $name === '' || mb_strlen($name, 'UTF-8') > 120) {
        throw new InvalidArgumentException('Kiểm tra lại mã, tên và ảnh biểu cảm.');
    }
    if (!empty($item['editing'])) {
        if (!chatbot_query($db, 'SELECT 1 FROM chatbot_emotion WHERE code=?', [$code])->fetchColumn()) {
            throw new InvalidArgumentException('Không tìm thấy biểu cảm.');
        }
        chatbot_query($db, 'UPDATE chatbot_emotion SET name=? WHERE code=?', [$name,$code]);
    } else {
        if (chatbot_query($db, 'SELECT 1 FROM chatbot_emotion WHERE code=?', [$code])->fetchColumn()) {
            throw new InvalidArgumentException('Mã biểu cảm đã tồn tại.');
        }
        chatbot_query($db, 'INSERT INTO chatbot_emotion(code,name) VALUES(?,?)', [$code,$name]);
    }
    return ['code'=>$code];
}

function chatbot_assign_emotion(PDO $db, int $answer, string $code): void
{
    if ($code === '') {
        chatbot_query($db, 'DELETE FROM chatbot_answer_emotion WHERE answer_id=?', [$answer]);
        return;
    }
    if (!chatbot_query($db, 'SELECT 1 FROM chatbot_emotion WHERE code=?', [$code])->fetchColumn()) {
        throw new InvalidArgumentException('Biểu cảm không tồn tại.');
    }
    chatbot_query($db, 'INSERT INTO chatbot_answer_emotion(answer_id,emotion_code) VALUES(?,?)
        ON DUPLICATE KEY UPDATE emotion_code=VALUES(emotion_code)', [$answer,$code]);
}

function chatbot_save(PDO $db, string $lang, array $item): array
{
    $id = (int)($item['id'] ?? 0);
    $parent = (int)($item['parent_id'] ?? 0);
    $key = trim($item['key'] ?? '');
    $norm = chatbot_key($key);
    $message = trim($item['msg'] ?? '');
    $fields = chatbot_fields($item);
    // Manual saves are ready to use. Keep the old status field only for data compatibility.
    $fields['status'] = 'passed';
    if ($norm === '' || $message === '') {
        throw new InvalidArgumentException('Kiểm tra lại câu nhập và phản hồi.');
    }
    $old = $id ? chatbot_query($db, 'SELECT * FROM chatbot_answer WHERE id=? AND lang=? FOR UPDATE', [$id, $lang])->fetch() : null;
    if ($id && !$old) {
        throw new InvalidArgumentException('Phản hồi không tồn tại.');
    }
    // A manual save is the admin's review for publication (see the editor notice).
    // Preserve imported ratings and excluded rows until an administrator reviews them individually.
    $fields['limit_level'] = 4;
    $parentSource = null;
    for ($next = $parent; $next; $next = (int)$row['parent_id']) {
        if ($next === $id) {
            throw new InvalidArgumentException('Liên kết này tạo vòng lặp hội thoại.');
        }
        $row = chatbot_query($db, 'SELECT parent_id,import_id FROM chatbot_answer WHERE lang=? AND id=? FOR UPDATE', [$lang, $next])->fetch();
        if (!$row) {
            throw new InvalidArgumentException('Không tìm thấy phản hồi cha cùng ngôn ngữ.');
        }
        $parentSource ??= $row['import_id'];
    }
    if (!$parent && empty($item['unlink'])) {
        $parentSource = $old['parent_import_id'] ?? null;
        if (!empty($old['parent_id'])) {
            throw new InvalidArgumentException('Hãy chọn bỏ liên kết cha để chuyển thành câu độc lập.');
        }
    }
    chatbot_query($db, 'INSERT INTO chatbot_question(lang,keyword,keyword_normalized) VALUES(?,?,?)
        ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', [$lang, $key, $norm]);
    $qid = $db->lastInsertId();
    $data = ['question_id' => $qid, 'parent_id' => $parent ?: null, 'parent_import_id' => $parentSource,
        'message' => $message] + $fields;
    $set = implode('=?,', array_keys($data)) . '=?';
    if ($old) {
        chatbot_query($db, "UPDATE chatbot_answer SET $set WHERE id=?", [...array_values($data), $id]);
    } else {
        chatbot_query($db, "INSERT INTO chatbot_answer SET $set, lang=?, import_id=?",
            [...array_values($data), $lang, 'chat-' . bin2hex(random_bytes(16))]);
        $id = (int)$db->lastInsertId();
    }
    if (array_key_exists('emotion_code', $item)) {
        chatbot_assign_emotion($db, $id, (string)$item['emotion_code']);
    }
    if ($old && $old['question_id'] != $qid) {
        chatbot_cleanup($db, $old['question_id']);
    }
    if ($fields['status']==='passed' && ($parent || $parentSource===null)) {
        chatbot_query($db,"UPDATE chatbot_unanswered SET state='resolved',resolved_answer_id=?,resolved_at=CURRENT_TIMESTAMP
            WHERE state='pending' AND lang=? AND keyword_normalized=?
            AND (? IS NULL OR sex_user=?) AND (? IS NULL OR sex_character=?)
            AND (?=0 OR parent_id=?)",[$id,$lang,$norm,
            $fields['sex_user'],$fields['sex_user'],$fields['sex_character'],$fields['sex_character'],$parent,$parent]);
    }
    return ['id' => $id, 'qid' => $qid];
}

function chatbot_cleanup(PDO $db, int $qid): void
{
    chatbot_query($db, 'DELETE FROM chatbot_question WHERE id=? AND NOT EXISTS
        (SELECT 1 FROM chatbot_answer WHERE question_id=?)', [$qid, $qid]);
}

function chatbot_export(PDO $db, string $lang): void
{
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $rows = chatbot_query($db, 'SELECT a.*, q.keyword, q.keyword_normalized, ae.emotion_code FROM chatbot_answer a
        JOIN chatbot_question q ON q.id=a.question_id LEFT JOIN chatbot_answer_emotion ae ON ae.answer_id=a.id WHERE a.lang=? ORDER BY a.id', [$lang]);
    header('Content-Disposition: attachment; filename="chat-' . $lang . '.json"');
    echo '{"all_item":[';
    $comma = '';
    foreach ($rows as $row) {
        $item = json_decode($row['metadata'] ?? '{}', true);
        if (chatbot_key($item['key'] ?? '') !== $row['keyword_normalized'] || !isset($item['key'])) {
            $item['key'] = $row['keyword'];
        }
        $item['id'] ??= $row['import_id'];
        $item['id_import'] = $row['import_id'];
        $item['lang'] = $lang;
        $item['msg'] = $row['message'];
        $item['pater'] = $row['parent_import_id'] ?? '';
        $item['date_create'] ??= gmdate('Y-m-d\TH:i:s\Z', strtotime($row['created_at']));
        unset($item['face'], $item['action'], $item['color'], $item['icon']);
        foreach (['status','func','sex_user','sex_character','limit'] as $field) {
            $v = $row[$field === 'limit' ? 'limit_level' : $field];
            if ($v !== null || isset($item[$field])) {
                $item[$field] = (string)$v;
            }
        }
        if ($row['emotion_code'] !== null) $item['emotion_code'] = $row['emotion_code'];
        else unset($item['emotion_code']);
        echo $comma, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $comma = ',';
    }
    echo ']}';
}

function chatbot_request(PDO $db, array $input): array
{
    $lang = strtolower(trim($input['lang'] ?? ''));
    if (!preg_match('/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?$/D', $lang)) {
        throw new InvalidArgumentException('Mã ngôn ngữ không hợp lệ.');
    }
    $id = (int)($input['id'] ?? 0);
    $select = 'SELECT a.id,a.question_id,a.parent_id,a.parent_import_id,a.import_id,a.message,a.status,
        a.sex_user,a.sex_character,a.func,a.limit_level,q.keyword,
        e.code emotion_code,e.name emotion_name,
        JSON_EXTRACT(a.metadata, \'$.reports\') reports, JSON_UNQUOTE(JSON_EXTRACT(a.metadata, \'$.lang\')) source_lang,
        (SELECT COUNT(*) FROM chatbot_answer c WHERE c.parent_id=a.id) children
        FROM chatbot_answer a JOIN chatbot_question q ON q.id=a.question_id
        LEFT JOIN chatbot_answer_emotion ae ON ae.answer_id=a.id LEFT JOIN chatbot_emotion e ON e.code=ae.emotion_code WHERE a.lang=?';
    switch ($input['op'] ?? '') {
        case 'generate_reply':
            require_once __DIR__ . '/chatbot_ai.php';
            global $pdo;
            return chatbot_ai_reply($input, static function (string $prompt) use ($pdo): string {
                return admin_gemini_complete($pdo, $prompt, 0.8);
            });
        case 'characters':
            return chatbot_query($db,'SELECT code,name,sex FROM chatbot_character ORDER BY name')->fetchAll();
        case 'character_images':
            return chatbot_query($db,'SELECT i.emotion_code,i.path,e.name FROM chatbot_character_image i JOIN chatbot_emotion e ON e.code=i.emotion_code WHERE i.character_code=? ORDER BY e.name',[$input['character_code'] ?? ''])->fetchAll();
        case 'character_save':
            return chatbot_character_save($db,$input['item'] ?? []);
        case 'character_upload':
            return chatbot_character_upload($db,$input['item'] ?? []);
        case 'emotions':
            return chatbot_query($db, 'SELECT e.code,e.name,
                (SELECT COUNT(*) FROM chatbot_answer_emotion ae WHERE ae.emotion_code=e.code) uses_count
                FROM chatbot_emotion e ORDER BY e.name')->fetchAll();
        case 'emotion_save':
            return chatbot_emotion_save($db, $input['item'] ?? []);
        case 'unanswered_delete':
            if ($id < 1) throw new InvalidArgumentException('Mã câu hỏi không hợp lệ.');
            $deleted=chatbot_query($db,'DELETE FROM chatbot_unanswered WHERE id=? AND lang=?',[$id,$lang])->rowCount();
            if ($deleted!==1) throw new InvalidArgumentException('Không tìm thấy mục chưa trả lời.');
            return ['deleted'=>$deleted];
        case 'unanswered':
            $state=$input['state'] ?? 'pending';
            if (!in_array($state,['pending','resolved'],true)) throw new InvalidArgumentException('Trạng thái không hợp lệ.');
            $search=trim((string)($input['search'] ?? ''));
            $offset=max(0,(int)($input['page'] ?? 0))*30;
            $where=['u.lang=?','u.state=?'];$params=[$lang,$state];
            if ($search!=='') {
                $where[]="u.keyword LIKE ? ESCAPE '!'";
                $params[]='%'.strtr($search,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            }
            return chatbot_query($db,'SELECT u.id,u.keyword,u.sex_user,u.sex_character,u.parent_id,u.hits,u.state,u.first_seen,u.last_seen,
                u.resolved_answer_id, p.id valid_parent
                FROM chatbot_unanswered u LEFT JOIN chatbot_answer p ON p.id=u.parent_id AND p.lang=u.lang
                WHERE '.implode(' AND ',$where)." ORDER BY u.hits DESC,u.last_seen DESC,u.id DESC LIMIT 31 OFFSET $offset",$params)->fetchAll();
        case 'stats':
            return chatbot_query($db, "SELECT lang, COUNT(DISTINCT question_id) questions, COUNT(*) total,
                COUNT(parent_id) linked, SUM(status <> 'passed') pending,
                SUM(parent_import_id IS NOT NULL AND parent_id IS NULL) unresolved
                FROM chatbot_answer GROUP BY lang ORDER BY total DESC")->fetchAll();
        case 'import':
            return chatbot_import($db, $lang, $input['items'] ?? []);
        case 'link':
            return chatbot_link($db, $lang);
        case 'save':
            return chatbot_save($db, $lang, $input['item']);
        case 'delete':
            $old = chatbot_query($db, 'SELECT question_id,import_id FROM chatbot_answer WHERE id=? AND lang=? FOR UPDATE', [$id, $lang])->fetch();
            if (!$old) {
                throw new InvalidArgumentException('Không tìm thấy phản hồi.');
            }
            if (chatbot_query($db, 'SELECT 1 FROM chatbot_answer WHERE lang=? AND parent_import_id=? AND id<>? LIMIT 1',
                [$lang, $old['import_id'], $id])->fetchColumn()) {
                throw new InvalidArgumentException('Còn câu nối tiếp. Hãy chuyển hoặc bỏ liên kết của các câu con trước.');
            }
            chatbot_query($db, 'DELETE FROM chatbot_answer WHERE id=?', [$id]);
            chatbot_cleanup($db, $old['question_id']);
            return [];
        case 'children':
        case 'one':
            $column = ['children'=>'parent_id', 'one'=>'id'][$input['op']];
            $after = max(0, (int)($input['after'] ?? 0));
            return chatbot_query($db, "$select AND a.$column=? AND a.id>? ORDER BY a.id LIMIT 51", [$lang, $id, $after])->fetchAll();
        case 'answers':
        case 'list':
            $where = ['q.lang=?'];
            $args = [$lang];
            $search = chatbot_key($input['search'] ?? '');
            if ($search !== '') {
                $like = '%' . strtr($search, ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%';
                $where[] = "(q.keyword_normalized LIKE ? ESCAPE '!' OR a.message LIKE ? ESCAPE '!' OR a.id=?)";
                array_push($args, $like, $like, ctype_digit($search) ? (int)$search : 0);
            }
            foreach (['sex_user','sex_character','status'] as $field) {
                if (($input[$field] ?? '') !== '') {
                    $where[] = "a.$field=?";
                    $args[] = $input[$field];
                }
            }
            if (!empty($input['unresolved'])) {
                $where[] = 'a.parent_import_id IS NOT NULL AND a.parent_id IS NULL';
            }
            if (!empty($input['reported'])) {
                $where[] = "JSON_LENGTH(a.metadata, '$.reports') > 0";
            }
            if ($input['op'] === 'answers') {
                $after = max(0, (int)($input['after'] ?? 0));
                return chatbot_query($db, $select . ' AND a.question_id=? AND a.id>? AND ' .
                    implode(' AND ', $where) . ' ORDER BY a.id LIMIT 51', [$lang, $id, $after, ...$args])->fetchAll();
            }
            $where[] = 'a.lang=?';
            $args[] = $lang;
            $offset = max(0, (int)($input['page'] ?? 0)) * 25;
            return chatbot_query($db, 'SELECT q.id,q.keyword,COUNT(*) matches,MAX(a.id) recent
                FROM chatbot_answer a JOIN chatbot_question q ON q.id=a.question_id WHERE '
                . implode(' AND ', $where) . " GROUP BY q.id,q.keyword ORDER BY recent DESC LIMIT 26 OFFSET $offset", $args)->fetchAll();
        case 'test':
            $minLevel=4;
            $match=chatbot_match_answer($db,$lang,chatbot_key($input['key']),(int)$input['sex_user'],(int)$input['sex_character'],(int)($input['parent'] ?? 0),$minLevel);
            if (!$match) return [];
            $row=chatbot_query($db,$select . ' AND a.id=?',[$lang,$match['id']])->fetch();
            return $row ? [$row + ['match_type'=>$match['match_type'],'match_score'=>$match['match_score']]] : [];
        case 'export':
            chatbot_export($db, $lang);
            exit;
    }
    throw new InvalidArgumentException('Thao tác không hợp lệ.');
}

try {
    $input = json_decode(file_get_contents('php://input'), true, 64, JSON_THROW_ON_ERROR);
    $db = admin_home_pdo();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec("SET SESSION sql_mode = CONCAT_WS(',', @@sql_mode, 'STRICT_TRANS_TABLES')");
    if (in_array($input['op'] ?? '', ['save','delete','import','link','emotion_save','character_save','character_upload','unanswered_delete'], true)) {
        $db->beginTransaction();
    }
    $response = chatbot_request($db, $input);
    if ($db->inTransaction()) {
        $db->commit();
    }
    echo json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(400);
    $reason = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Không xử lý được dữ liệu. Kiểm tra kết nối và định dạng của lô đang nhập.';
    if ($e instanceof PDOException && $e->getCode() === '42S02') {
        $reason = 'Chưa có bảng Chat Bot AI. Hãy chạy install.php trong CarrotAdmin.';
    } elseif ($e instanceof PDOException && $e->getCode() === '22001') {
        $reason = 'Một trường vượt độ dài cho phép. Kiểm tra lại nội dung hoặc mã nguồn.';
    }
    error_log('Chatbot: ' . get_class($e) . ' ' . $e->getCode() . ' line ' . $e->getLine());
    echo json_encode(['error' => $reason]);
}
