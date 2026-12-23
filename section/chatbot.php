<?php
if (empty($_SESSION['admin_user']) || empty($_SESSION['chatbot_token'])) {
    exit;
}
$chatbotLanguages = [];
foreach ($languageOptions ?? [] as $option) {
    $code = strtolower(trim((string)($option['lang_key'] ?? '')));
    // Chatbot currently supports language codes up to 12 ASCII characters.
    if (preg_match('/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?$/D', $code) && strlen($code)<=12) {
        $option['lang_key'] = $code;
        $chatbotLanguages[$code] = $option;
    }
}
$chatbotLanguages['vi'] ??= ['lang_key'=>'vi','countries'=>'Việt Nam'];
ksort($chatbotLanguages);
?>
<div id="chatbot" data-token="<?= htmlspecialchars($_SESSION['chatbot_token']) ?>">
    <div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
        <nav class="nav nav-pills me-auto" aria-label="Chat Bot AI">
            <button type="button" class="nav-link" data-tab="overview">Tổng quan</button>
            <button type="button" class="nav-link" data-tab="list">Hội thoại</button>
            <button type="button" class="nav-link" data-tab="unanswered">Chưa trả lời</button>
            <button type="button" class="nav-link" data-tab="characters">Nhân vật</button>
            <button type="button" class="nav-link" data-tab="emotions">Biểu cảm</button>
            <button type="button" class="nav-link" data-tab="import">Import / Export</button>
            <button type="button" class="nav-link" data-tab="test">Chat thử</button>
        </nav>
        <div class="d-flex align-items-center gap-2">
            <label for="cb-lang">Ngôn ngữ</label>
            <div style="width:clamp(170px,25vw,320px)">
                <select id="cb-lang" class="form-select" style="width:100%" aria-label="Ngôn ngữ chatbot">
                    <?= admin_language_select_options(array_values($chatbotLanguages), 'vi') ?>
                </select>
            </div>
        </div>
        <button type="button" class="btn btn-success" id="cb-new">+ Thêm hội thoại</button>
    </div>
    <div role="alert" id="cb-notice" hidden></div>
    <section class="glass-panel p-3" data-panel="overview">
        <h2 class="h5">Kho hội thoại theo ngôn ngữ</h2>
        <div class="table-responsive"><table class="table align-middle">
            <thead><tr><th>Ngôn ngữ</th><th>Câu nhập</th><th>Phản hồi</th><th>Đã nối cha</th><th>Chưa nối cha</th></tr></thead>
            <tbody id="cb-stats"></tbody>
        </table></div>
        <p class="text-muted mb-0">Chọn một ngôn ngữ để xem hội thoại. Chọn ngôn ngữ từ danh sách Country ở phía trên hoặc chọn file chat-vi.json trong Import / Export để bắt đầu.</p>
    </section>
    <section data-panel="list" hidden>
        <form id="cb-filters" class="glass-panel p-3 mb-3 d-flex flex-wrap gap-2 align-items-center">
            <input class="form-control flex-grow-1 w-auto" type="search" name="search" placeholder="Câu nhập, phản hồi hoặc ID" aria-label="Tìm kiếm">
            <?php foreach (['sex_user'=>'Người dùng','sex_character'=>'Nhân vật'] as $field=>$title): ?>
                <select class="form-select w-auto" name="<?= $field ?>" aria-label="<?= $title ?>"><option value=""><?= $title ?></option><option value="0"><?= $title ?>: Nam</option><option value="1"><?= $title ?>: Nữ</option></select>
            <?php endforeach; ?>
            <label><input type="checkbox" name="unresolved"> Chưa nối cha</label>
            <label><input type="checkbox" name="reported"> Có báo cáo</label>
            <button class="btn btn-primary">Tìm</button>
            <button class="btn btn-outline-secondary" type="reset">Xóa lọc</button>
        </form>
        <div id="cb-results" class="glass-panel px-3"></div>
        <div class="d-flex gap-3 align-items-center mt-3 justify-content-center">
            <button type="button" class="btn btn-outline-secondary" id="cb-prev">Trước</button>
            <span id="cb-page"></span>
            <button type="button" class="btn btn-outline-secondary" id="cb-next">Sau</button>
        </div>
    </section>


    <section class="glass-panel p-3" data-panel="unanswered" hidden>
        <h2 class="h5">Câu hỏi chưa trả lời</h2>
        <p class="text-muted">Những câu app không tìm được phản hồi. Các câu trùng được gộp và đếm số lần gặp. Bấm Soạn phản hồi rồi lưu để câu hỏi tự chuyển sang Đã xử lý.</p>
        <form id="cb-unanswered-filter" class="d-flex flex-wrap gap-2 mb-3">
            <input class="form-control w-auto flex-grow-1" type="search" name="search" placeholder="Tìm câu hỏi">
            <select class="form-select w-auto" name="state"><option value="pending">Chờ xử lý</option><option value="resolved">Đã xử lý</option></select>
            <button class="btn btn-primary">Tìm</button>
        </form>
        <div class="table-responsive"><table class="table align-middle">
            <thead><tr><th>Câu hỏi</th><th>Giới tính</th><th>Số lần</th><th>Lần cuối</th><th>Thao tác</th></tr></thead>
            <tbody id="cb-unanswered-rows"></tbody>
        </table></div>
        <div class="d-flex gap-2 align-items-center justify-content-center">
            <button type="button" class="btn btn-outline-secondary" id="cb-unanswered-prev">Trước</button><span id="cb-unanswered-page"></span>
            <button type="button" class="btn btn-outline-secondary" id="cb-unanswered-next">Sau</button>
        </div>
    </section>
    <section class="glass-panel p-3" data-panel="characters" hidden>
        <h2 class="h5">Nhân vật chatbot</h2>
        <form id="cb-character-form" class="d-flex gap-2 flex-wrap align-items-end mb-3">
            <input type="hidden" name="editing">
            <label>Mã nhân vật<input class="form-control" name="code" pattern="[a-z0-9_]{1,64}" maxlength="64" required></label>
            <label>Tên<input class="form-control" name="name" maxlength="120" required></label>
            <label>Giới tính<select class="form-select" name="sex"><option value="0">Nam</option><option value="1">Nữ</option></select></label>
            <button class="btn btn-success">Lưu nhân vật</button>
            <button type="reset" class="btn btn-outline-secondary">Thêm mới</button>
        </form>
        <div id="cb-characters" class="d-flex flex-wrap gap-2 mb-3"></div>
        <h3 class="h6">Ảnh theo biểu cảm</h3>
        <form id="cb-character-upload" class="d-flex gap-2 flex-wrap align-items-end mb-3">
            <label>Nhân vật<select class="form-select" name="character_code" required></select></label>
            <label>Trạng thái<select class="form-select" name="emotion_code" required></select></label>
            <label>Ảnh<input class="form-control" name="image" type="file" accept="image/png,image/jpeg,image/webp" required></label>
            <button class="btn btn-primary">Tải ảnh lên</button>
        </form>
        <div id="cb-character-images" class="d-flex flex-wrap gap-3"></div>
    </section>
    <section class="glass-panel p-3" data-panel="emotions" hidden>
        <h2 class="h5">Biểu cảm nhân vật</h2>
        <p class="text-muted">Tạo trạng thái dùng chung rồi gán vào từng phản hồi. Mỗi nhân vật có bộ ảnh riêng trong tab Nhân vật.</p>
        <form id="cb-emotion-form" class="d-flex gap-2 flex-wrap align-items-end mb-3">
            <input type="hidden" name="editing">
            <label>Mã trạng thái<input class="form-control" name="code" pattern="[a-z0-9_]{1,64}" maxlength="64" placeholder="vi_du" required></label>
            <label>Tên biểu cảm<input class="form-control" name="name" maxlength="120" required></label>
            <button class="btn btn-success">Lưu biểu cảm</button>
            <button type="reset" class="btn btn-outline-secondary">Thêm mới</button>
        </form>
        <div class="table-responsive"><table class="table align-middle">
            <thead><tr><th>Mã</th><th>Tên</th><th>Số phản hồi</th><th></th></tr></thead>
            <tbody id="cb-emotions"></tbody>
        </table></div>
    </section>
    <section class="glass-panel p-3" data-panel="import" hidden>
        <h2 class="h5">Nhập kho hội thoại JSON</h2>
        <p>Chọn file có mảng <code>all_item</code>. Mã ngôn ngữ lấy từ tên file và có thể sửa trước khi nhập. Bản ghi trùng ID trong cùng ngôn ngữ sẽ được bỏ qua.</p>
        <input type="file" id="cb-file" accept=".json,application/json" class="form-control mb-3">
        <pre id="cb-preview" class="text-wrap text-break"></pre>
        <progress class="w-100" id="cb-progress" max="1" value="0"></progress>
        <p id="cb-log" role="status"></p>
        <div class="d-flex gap-2 flex-wrap">
            <button type="button" id="cb-start" class="btn btn-success" disabled>Bắt đầu nhập</button>
            <button type="button" id="cb-pause" class="btn btn-outline-secondary" disabled>Tạm dừng</button>
            <button type="button" id="cb-link" class="btn btn-outline-primary">Nối lại hội thoại</button>
            <button type="button" id="cb-export" class="btn btn-outline-primary">Xuất JSON theo ngôn ngữ</button>
        </div>
        <p class="small text-muted mt-3 mb-0">Nếu bị gián đoạn, chọn lại cùng file và nhập lại để hoàn tất các lô còn thiếu. Bản xuất quản trị chứa toàn bộ hội thoại và thông tin tác giả.</p>
    </section>
    <section class="glass-panel p-3" data-panel="test" hidden>
        <form id="cb-chat">
            <div class="d-flex flex-wrap gap-2">
                <?php foreach (['sex_user'=>'Người dùng','sex_character'=>'Nhân vật'] as $field=>$title): ?>
                    <label><?= $title ?><select class="form-select" name="<?= $field ?>"><option value="0">Nam</option><option value="1" <?= $field==='sex_character'?'selected':'' ?>>Nữ</option></select></label>
                <?php endforeach; ?>
                <button type="reset" class="btn btn-outline-secondary align-self-end">Bắt đầu lại</button>
            </div>
            <div id="cb-messages" class="py-3 overflow-auto" style="max-height:50vh" aria-live="polite"></div>
            <div class="input-group"><input name="key" class="form-control" placeholder="Nhập tin nhắn thử…" required maxlength="500"><button class="btn btn-primary">Gửi</button></div>
        </form>
    </section>
    <dialog class="border-0 shadow rounded-3 p-4" style="width:min(660px,95vw)" id="cb-dialog">
        <form id="cb-editor">
            <div class="d-flex justify-content-between mb-3"><h2 id="cb-title" class="h5"></h2>
                <button type="button" class="btn-close" aria-label="Đóng" id="cb-close"></button></div>
            <div id="cb-error" class="text-danger mb-2" role="alert"></div>
            <input type="hidden" name="id">
            <label class="w-100 mb-2">Câu người dùng<input class="form-control" name="key" required maxlength="500"></label>
            <label class="w-100 mb-2">Phản hồi<textarea class="form-control" rows="3" name="msg" required></textarea></label>
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <button type="button" id="cb-generate-ai" class="btn btn-sm btn-outline-primary" title="Gửi câu người dùng đến Gemini để tạo phản hồi nháp">✦ Yêu cầu AI</button>
                <span class="small text-muted">Chèn vào phản hồi:</span>
                <button type="button" class="btn btn-sm btn-outline-primary" data-insert-token="{ten_user}" title="Chèn {ten_user}">Tên người dùng</button>
                <button type="button" class="btn btn-sm btn-outline-primary" data-insert-token="{ten_nv}" title="Chèn {ten_nv}">Tên nhân vật</button>
            </div>
            <p class="small text-muted mb-2">Yêu cầu AI gửi câu người dùng và lựa chọn ngôn ngữ, giới tính đến Gemini để tạo bản nháp. Không tự lưu.</p>
            <p class="small text-muted mb-2">Chỉ lưu phản hồi đã kiểm tra và phù hợp để phát hành trong ứng dụng.</p>
            <p class="small text-muted mb-2">Biến tên: <code>{ten_user}</code> tên người dùng, <code>{ten_nv}</code> tên nhân vật. App sẽ tự thay khi hiển thị và đọc.</p>
            <div class="row g-2">
                <?php foreach (['sex_user'=>'Giới tính người dùng','sex_character'=>'Giới tính nhân vật'] as $field=>$title): ?>
                    <label class="col-6 col-md-4"><?= $title ?><select class="form-select" name="<?= $field ?>" data-gender-select>
                        <option value="">Không giới hạn</option>
                        <option value="0">Nam</option>
                        <option value="1">Nữ</option>
                    </select></label>
                <?php endforeach; ?>
                <label class="col-6 col-md-4">Chức năng<input class="form-control" name="func" maxlength="50"></label>
                <label class="col-12">Biểu cảm nhân vật (CarrotChatbot)<select class="form-select" name="emotion_code" id="cb-emotion-select"><option value="">Không gán / mặc định</option></select></label>
                <div class="col-6"><label for="cb-parent-id">ID phản hồi cha</label><div class="input-group">
                    <input id="cb-parent-id" class="form-control" type="number" min="1" name="parent_id">
                    <button type="button" class="btn btn-outline-secondary" id="cb-view-parent" disabled>Xem</button>
                </div></div>
                <label class="col-6 align-self-end pb-2"><input type="checkbox" name="unlink"> Bỏ liên kết cha</label>
                <div class="col-12" id="cb-parent-preview" hidden aria-live="polite"></div>
            </div>
            <p class="small text-muted mt-2 text-break" id="cb-source"></p>
            <div class="d-flex gap-2 flex-wrap"><button class="btn btn-success">Lưu phản hồi</button>
                <button class="btn btn-outline-success" value="more">Lưu và thêm tiếp</button></div>
        </form>
    </dialog>
</div>
<script src="chatbot.js?v=22" defer></script>
