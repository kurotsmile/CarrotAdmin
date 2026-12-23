<?php
declare(strict_types=1);

/** SQL-only candidate scoring. No embeddings, external API, or changes to answers. */
function chatbot_search_fold(string $text): string
{
    $map=[
        'a'=>'àáạảãâầấậẩẫăằắặẳẵ','e'=>'èéẹẻẽêềếệểễ','i'=>'ìíịỉĩ',
        'o'=>'òóọỏõôồốộổỗơờớợởỡ','u'=>'ùúụủũưừứựửữ','y'=>'ỳýỵỷỹ','d'=>'đ'
    ];
    $text=mb_strtolower($text,'UTF-8');
    foreach($map as $to=>$from) {
        $text=str_replace(preg_split('//u',$from,-1,PREG_SPLIT_NO_EMPTY),$to,$text);
    }
    return $text;
}
function chatbot_search_query(PDO $db,string $sql,array $params): PDOStatement
{
    $stmt=$db->prepare($sql);$stmt->execute($params);return $stmt;
}
function chatbot_content_limit($value): int
{
    if (!in_array($value,[0,1,2,3,4,'0','1','2','3','4'],true)) {
        throw new InvalidArgumentException('Giới hạn nội dung không hợp lệ.');
    }
    return (int)$value;
}
function chatbot_match_answer(PDO $db,string $lang,string $key,int $sexUser,int $sexCharacter,int $parent,?int $minLevel=4): ?array
{
    $eligibility="a.lang=? AND TRIM(a.message)<>'' AND (a.sex_user IS NULL OR a.sex_user=?)
        AND (a.sex_character IS NULL OR a.sex_character=?)
        AND (a.parent_id=? OR (a.parent_id IS NULL AND a.parent_import_id IS NULL))";
    $eligible=[$lang,$sexUser,$sexCharacter,$parent];
    // NULL and legacy codes outside the 0–4 scale are unclassified, not safe by default.
    // A null threshold is used only to distinguish a filtered answer from an unanswered question.
    if ($minLevel !== null) {
        $eligibility .= ' AND a.limit_level BETWEEN ? AND 4';
        $eligible[] = chatbot_content_limit($minLevel);
    }
    $base="FROM chatbot_question q JOIN chatbot_answer a ON a.question_id=q.id
        WHERE q.lang=? AND $eligibility";
    $order="ORDER BY (a.parent_id IS NOT NULL) DESC, RAND() LIMIT 1";
    $exact=chatbot_search_query($db,"SELECT a.id $base AND q.keyword_normalized=? $order",[$lang,...$eligible,$key])->fetchColumn();
    if($exact!==false)return ['id'=>(int)$exact,'match_type'=>'exact','match_score'=>1.0];

    // Normalizes punctuation and accents via the indexed Unicode collation.
    $normalized=chatbot_search_query($db,"SELECT TRIM(REGEXP_REPLACE(REPLACE(LOWER(CONVERT(? USING utf8mb4)),'đ','d'),'[^[:alnum:]]+',' '))",[$key])->fetchColumn();
    if(!$normalized)return null;
    $near=chatbot_search_query($db,"SELECT a.id $base AND q.search_key=CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci
        ORDER BY (a.parent_id IS NOT NULL) DESC,(BINARY q.search_key=BINARY ?) DESC,RAND() LIMIT 1",[$lang,...$eligible,$normalized,$normalized])->fetchColumn();
    if($near!==false)return ['id'=>(int)$near,'match_type'=>'normalized','match_score'=>0.99];

    $words=explode(' ',$normalized);
    $n=count($words);
    if($n<3||$n>14)return null; // very short or long unmatched text is too ambiguous
    $distinct=array_values(array_unique($words));
    $stop=explode(' ','em anh toi ban minh cau co khong ko k chua chang gi nao the vay roi thi la ma oi nhe a ha nhi nhe cua mot voi va hay neu do nay kia day qua rat how you i me the a an to is am are it not no do did does');
    // Vietnamese "ăn" must remain a meaningful term; English "an" is a stopword.
    if($lang==='vi')$stop=array_values(array_diff($stop,['an']));
    $content=array_values(array_filter($distinct,static fn($word)=>!in_array(chatbot_search_fold($word),$stop,true)));
    if(!$content)return null;
    $expr=function(array $tokens,array &$args): string {
        $parts=[];
        foreach($tokens as $token){
            $parts[]="(LOCATE(CONCAT(' ',CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci,' '),CONCAT(' ',q.search_folded,' '))>0)";
            $args[]=chatbot_search_fold($token);
        }
        return $parts?'('.implode('+',$parts).')':'0';
    };
    $args=[];
    $shared=$expr($distinct,$args);
    $important=$expr($content,$args);
    $pairs=[];
    for($i=0;$i<$n-1;$i++)$pairs[]=$words[$i].' '.$words[$i+1];
    $bigrams=$expr(array_values(array_unique($pairs)),$args);
    // Keep negations aligned: e.g. "yêu" vs "không yêu" cannot be fuzzy matches.
    $guard=[];
    $folded=array_map('chatbot_search_fold',$words);
    $guardArgs=[];
    foreach([['khong','ko','k'],['chua'],['chang'],['never','not','no']] as $group){
        $check=$expr($group,$guardArgs);
        $positive=(bool)array_intersect($group,$folded);
        $guard[]=$check.($positive?'>0':'=0');
    }
    $min=max(2,$n-2);$max=$n+2;
    $minShared=(int)ceil($n*0.60);
    $threshold=$n===3?0.68:0.66;
    $pairCount=max(1,count(array_unique($pairs)));
    // Scoring runs in MariaDB on a language/word-count indexed candidate set.
    $sql="SELECT hit.id,hit.shared,hit.important,hit.bigrams,
        (0.82*(2*hit.shared/($n+hit.words))+0.18*(hit.bigrams/$pairCount)) score
        FROM (SELECT q.id,q.search_word_count words,$shared shared,$important important,$bigrams bigrams
        FROM chatbot_question q
        WHERE q.lang=? AND q.search_word_count BETWEEN ? AND ? AND ".implode(' AND ',$guard)."
          AND EXISTS (SELECT 1 FROM chatbot_answer a WHERE a.question_id=q.id AND $eligibility)
        ) hit
        WHERE hit.shared >= $minShared AND hit.important>=1 AND hit.bigrams>=1
        HAVING score >= $threshold
        ORDER BY score DESC,hit.important DESC,hit.id ASC LIMIT 1";
    $candidate=chatbot_search_query($db,$sql,[...$args,$lang,$min,$max,...$guardArgs,...$eligible])->fetch(PDO::FETCH_ASSOC);
    if(!$candidate)return null;
    $id=chatbot_search_query($db,"SELECT a.id FROM chatbot_answer a WHERE a.question_id=? AND $eligibility $order",
        [(int)$candidate['id'],...$eligible])->fetchColumn();
    return $id===false?null:['id'=>(int)$id,'match_type'=>'similar','match_score'=>round((float)$candidate['score'],3)];
}
