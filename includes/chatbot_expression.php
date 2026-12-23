<?php
declare(strict_types=1);

/** Runtime-only fallback; never writes or guesses legacy numeric face codes. */
function chatbot_choose_expression(array $images, ?string $assigned, string $message, string $previous): array
{
    if ($assigned !== null) {
        $code = isset($images[$assigned]) ? $assigned : 'default';
        return ['code'=>$code, 'path'=>$images[$code] ?? null, 'source'=>'assigned'];
    }
    // Match explicit emotional clues before selecting among plausible expressions.
    $patterns = [
        ['/(?:buồn ngủ|đi ngủ|mệt quá|ngủ ngon|sleepy|good night|so tired)/iu', ['buon_ngu','suy_nghi']],
        ['/(?:khóc|buồn quá|đau lòng|sad|crying|heartbroken)/iu', ['buon_khoc','suy_nghi']],
        ['/(?:tức giận|giận quá|bực mình|angry|furious)/iu', ['tuc_gian','gian_doi']],
        ['/(?:giận dỗi|dỗi|hờn|sulking)/iu', ['gian_doi','ngai_ngung']],
        ['/(?:bất ngờ|ngạc nhiên|thật sao|wow|surprise|really\?)/iu', ['ngac_nhien','suy_nghi']],
        ['/(?:hôn|kiss|yêu em|yêu anh|love you|thương anh|thương em)/iu', ['hon_gio','hanh_phuc','ngai_ngung']],
        ['/(?:xin chào|chào|hello|\bhi\b|\bhey\b)/iu', ['vay_chao','hanh_phuc','ngai_ngung']],
        ['/(?:ngại|đỏ mặt|xấu hổ|shy|blush)/iu', ['ngai_ngung','hanh_phuc']],
        ['/(?:vui|hạnh phúc|haha|hihi|happy|great|glad)/iu', ['hanh_phuc','ngai_ngung']],
    ];
    $pool=['hanh_phuc','suy_nghi','ngai_ngung','ngac_nhien'];
    foreach ($patterns as [$pattern,$candidates]) {
        if (preg_match($pattern,$message)) {$pool=$candidates;break;}
    }
    $available=array_values(array_filter($pool,static fn($code)=>isset($images[$code])));
    if (!$available) {
        // Custom characters with other states can still use their uploaded assets.
        $available=array_values(array_filter(array_keys($images),static fn($code)=>$code!=='default'));
    }
    if (count($available)>1) {
        $different=array_values(array_filter($available,static fn($code)=>$code!==$previous));
        if ($different) $available=$different;
    }
    $code=$available ? $available[array_rand($available)] : 'default';
    return ['code'=>$code,'path'=>$images[$code] ?? null,'source'=>'automatic'];
}
