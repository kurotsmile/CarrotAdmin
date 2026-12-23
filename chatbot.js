(() => {
    const root = document.getElementById('chatbot');
    const el = name => document.getElementById('cb-' + name);
    const language = () => el('lang').value.trim().toLowerCase();
    const count = value => Number(value).toLocaleString('vi-VN');
    const formData = form => Object.fromEntries(new FormData(form));
    let page = 0, filters = {}, previous = 0, requestNumber = 0;
    let records = [], cursor = 0, added = 0, paused = false, importing = false;
    const editor = el('editor'), dialog = el('dialog');
    // Insert at the saved text selection, not at the end of the message.
    editor.querySelectorAll('[data-insert-token]').forEach(chip => {
        chip.addEventListener('mousedown', event => event.preventDefault());
        chip.addEventListener('click', () => {
            const message = editor.elements.msg;
            const token = chip.dataset.insertToken;
            const start = message.selectionStart ?? message.value.length;
            const end = message.selectionEnd ?? start;
            message.setRangeText(token, start, end, 'end');
            message.focus();
            message.dispatchEvent(new Event('input', {bubbles:true}));
        });
    });

    function node(tag, text, classes = '') {
        const n = document.createElement(tag);
        n.className = classes;
        n.textContent = text;
        return n;
    }
    function notify(text = '', error = false) {
        const box = dialog.open ? el('error') : el('notice');
        box.textContent = text;
        box.hidden = !text;
        box.className = error ? 'alert alert-danger' : 'alert alert-success';
    }
    function run(fn) {
        return async event => {
            event?.preventDefault();
            try {
                await fn(event);
            } catch (e) {
                notify(e.message, true);
            }
        };
    }
    function button(text, fn, style = 'outline-primary') {
        const b = node('button', text, 'btn btn-sm btn-' + style);
        b.type = 'button';
        b.onclick = run(fn);
        return b;
    }
    async function api(op, args = {}) {
        const response = await fetch('index.php?section=chatbot', {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-Chatbot-Token': root.dataset.token},
            body: JSON.stringify({op, lang: language(), ...args})
        });
        if (!response.headers.get('content-type')?.includes('application/json')) {
            throw Error('Không nhận được dữ liệu. Kiểm tra phiên đăng nhập và giới hạn gửi dữ liệu.');
        }
        if (op === 'export' && response.ok) return response.blob();
        const data = await response.json();
        if (!response.ok) throw Error(data.error || 'Không xử lý được yêu cầu.');
        return data;
    }

    const generateAI = el('generate-ai');
    let draftRequest = 0;
    function resetDraftAI() {
        draftRequest++;
        generateAI.disabled = false;
        generateAI.textContent = '✦ Yêu cầu AI';
    }
    generateAI.onclick = async () => {
        const key = editor.elements.key.value.trim();
        if (!key) {
            notify('Nhập câu người dùng trước khi yêu cầu AI.', true);
            editor.elements.key.focus();
            return;
        }
        const fields = editor.elements;
        const snapshot = () => JSON.stringify([language(), fields.id.value, fields.key.value,
            fields.sex_user.value, fields.sex_character.value, fields.msg.value, fields.parent_id.value]);
        const original = snapshot();
        const request = ++draftRequest;
        generateAI.disabled = true;
        generateAI.textContent = 'Đang tạo…';
        el('error').hidden = true;
        try {
            const result = await api('generate_reply', {key, sex_user: fields.sex_user.value,
                sex_character: fields.sex_character.value});
            if (!dialog.open || request !== draftRequest) return;
            if (snapshot() !== original) {
                notify('Nội dung đã thay đổi trong lúc AI xử lý. Bấm Yêu cầu AI để tạo lại.', true);
                return;
            }
            if (typeof result.message !== 'string' || !result.message.trim()) {
                throw Error('AI chưa trả về nội dung.');
            }
            fields.msg.value = result.message;
            fields.msg.dispatchEvent(new Event('input', {bubbles:true}));
            fields.msg.focus();
            notify('Đã tạo phản hồi nháp. Anh có thể sửa trước khi lưu.');
        } catch (error) {
            if (dialog.open && request === draftRequest) notify(error.message, true);
        } finally {
            if (request === draftRequest) resetDraftAI();
        }
    };
    dialog.addEventListener('close', () => { if (!dialog.open) resetDraftAI(); });

    let emotions = [];
    async function loadEmotions() {
        emotions = await api('emotions');
        const table = el('emotions');
        table.replaceChildren();
        for (const row of emotions) {
            const tr = node('tr', '');
            for (const key of ['code','name','uses_count']) tr.append(node('td', row[key]));
            const td = node('td','');
            td.append(button('Sửa', () => {
                const form = el('emotion-form');
                for (const key of ['code','name']) form.elements[key].value = row[key];
                form.elements.editing.value = '1';
                form.elements.code.readOnly = true;
                form.elements.name.focus();
            }));
            tr.append(td);
            table.append(tr);
        }
        const select = el('emotion-select');
        const selected = select.value;
        select.replaceChildren(new Option('Không gán / mặc định', ''));
        for (const row of emotions) select.append(new Option(row.name + ' (' + row.code + ')', row.code));
        select.value = selected;
    }
    const emotionForm = el('emotion-form');
    emotionForm.onreset = () => { emotionForm.elements.code.readOnly = false; };
    emotionForm.onsubmit = run(async () => {
        const item = formData(emotionForm);
        await api('emotion_save', {item});
        emotionForm.reset();
        await loadEmotions();
        notify('Đã lưu biểu cảm.');
    });

    const characterForm=el('character-form'), uploadForm=el('character-upload');
    async function loadCharacterImages(){
        const list=el('character-images');
        list.replaceChildren();
        const code=uploadForm.elements.character_code.value;
        if(!code)return;
        const rows=await api('character_images',{character_code:code});
        for(const row of rows){
            const box=node('div','','border rounded p-2 text-center');
            const img=document.createElement('img');
            img.src=row.path; img.alt=row.name; img.loading='lazy'; img.style.cssText='width:110px;height:145px;object-fit:contain';
            box.append(img,node('div',row.name,'small'));list.append(box);
        }
    }
    async function loadCharacters(){
        await loadEmotions();
        const rows=await api('characters');
        const choice=uploadForm.elements.character_code, selected=choice.value;
        choice.replaceChildren();
        const list=el('characters');list.replaceChildren();
        for(const row of rows){
            choice.append(new Option(row.name,row.code));
            list.append(button(row.name+' · '+(Number(row.sex)===1?'Nữ':'Nam'),()=>{
                for(const key of ['code','name','sex'])characterForm.elements[key].value=row[key];
                characterForm.elements.editing.value='1';characterForm.elements.code.readOnly=true;
                choice.value=row.code;return loadCharacterImages();
            }));
        }
        if(rows.some(r=>r.code===selected))choice.value=selected;
        uploadForm.elements.emotion_code.replaceChildren(...emotions.map(r=>new Option(r.name,r.code)));
        await loadCharacterImages();
    }
    characterForm.onreset=()=>{characterForm.elements.code.readOnly=false;};
    characterForm.onsubmit=run(async()=>{
        const result=await api('character_save',{item:formData(characterForm)});
        characterForm.reset();await loadCharacters();uploadForm.elements.character_code.value=result.code;
        await loadCharacterImages();notify('Đã lưu nhân vật.');
    });
    uploadForm.elements.character_code.onchange=run(loadCharacterImages);
    uploadForm.onsubmit=run(async()=>{
        const file=uploadForm.elements.image.files[0];
        if(!file||file.size>4194304)throw Error('Chọn ảnh tối đa 4 MB.');
        const item={character_code:uploadForm.elements.character_code.value,emotion_code:uploadForm.elements.emotion_code.value};
        const reader=new FileReader();
        item.image=await new Promise((resolve,reject)=>{reader.onload=()=>resolve(String(reader.result).split(',')[1]);reader.onerror=reject;reader.readAsDataURL(file);});
        await api('character_upload',{item});uploadForm.elements.image.value='';await loadCharacterImages();notify('Đã tải ảnh lên.');
    });

    let unansweredPage=0;
    async function loadUnanswered(page=0){
        const rows=await api('unanswered',{...formData(el('unanswered-filter')),page});
        if(!rows.length&&page>0)return loadUnanswered(page-1);
        unansweredPage=page;
        el('unanswered-prev').disabled=page===0;el('unanswered-next').disabled=rows.length<=30;
        el('unanswered-page').textContent='Trang '+(page+1);
        const list=el('unanswered-rows');list.replaceChildren();
        for(const row of rows.slice(0,30)){
            const tr=node('tr','');
            const question=node('td',row.keyword,'text-break');
            if(row.parent_id)question.append(node('small',' · Câu cha #'+row.parent_id,'text-muted'));
            const genders = node('td','');
            genders.append(genderBadge(row.sex_user),node('span',' → ','text-muted'),genderBadge(row.sex_character));
            tr.append(question,genders,node('td',row.hits),node('td',row.last_seen));
            const action=node('td','');
            if(row.state==='pending')action.append(button('Soạn phản hồi',()=>edit({keyword:row.keyword,sex_user:row.sex_user,sex_character:row.sex_character,parent_id:row.valid_parent||''}),'primary'));
            else if(row.resolved_answer_id)action.append(button('Xem phản hồi',async()=>{
                const [reply]=await api('one',{id:row.resolved_answer_id});
                if(reply)return edit(reply);notify('Phản hồi đã không còn tồn tại.',true);
            }));
            action.append(button('Xóa',async()=>{
                if(!confirm('Xóa mục chưa trả lời #' + row.id + '? Phản hồi đã soạn (nếu có) sẽ không bị xóa.'))return;
                await api('unanswered_delete',{id:row.id});
                await loadUnanswered(unansweredPage);
                notify('Đã xóa mục #' + row.id);
            },'outline-danger'));
            action.className='d-flex flex-wrap gap-2';
            tr.append(action);list.append(tr);
        }
        if(!rows.length){const tr=node('tr','');const td=node('td','Không có câu hỏi trong danh sách này.','text-muted');td.colSpan=5;tr.append(td);list.append(tr);}
    }
    el('unanswered-filter').onsubmit=run(()=>loadUnanswered(0));
    el('unanswered-prev').onclick=run(()=>loadUnanswered(unansweredPage-1));
    el('unanswered-next').onclick=run(()=>loadUnanswered(unansweredPage+1));
    function ensureLanguage(code) {
        code=String(code || '').trim().toLowerCase();
        if (!/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?$/.test(code) || code.length>12) return false;
        const select=el('lang');
        if (![...select.options].some(option=>option.value===code)) {
            select.append(new Option(code+' - Mã dữ liệu hiện có',code));
        }
        return true;
    }
    function selectLanguage(code) {
        if (!ensureLanguage(code)) throw Error('Mã ngôn ngữ không hợp lệ.');
        el('lang').value=String(code).trim().toLowerCase();
        // Update Select2 display only: import/stat navigation already calls changeLanguage.
        if (window.jQuery && window.jQuery.fn.select2 && window.jQuery(el('lang')).data('select2')) {
            window.jQuery(el('lang')).trigger('change.select2');
        }
    }
    async function stats() {
        const rows = await api('stats');
        el('stats').replaceChildren();
        for (const row of rows) {
            if (!ensureLanguage(row.lang)) continue;
            const tr = node('tr', '');
            const td = node('td', '');
            td.append(button(row.lang, () => {
                selectLanguage(row.lang);
                changeLanguage();
                return tab('list');
            }));
            tr.append(td);
            for (const field of ['questions','total','linked','unresolved']) {
                tr.append(node('td', count(row[field])));
            }
            el('stats').append(tr);
        }
    }
    async function tab(name) {
        notify();
        root.querySelectorAll('[data-panel]').forEach(n => n.hidden = n.dataset.panel !== name);
        root.querySelectorAll('[data-tab]').forEach(n => n.classList.toggle('active', n.dataset.tab === name));
        if (name === 'overview') await stats();
        if (name === 'list') await list(0);
        if (name === 'unanswered') await loadUnanswered(0);
        if (name === 'emotions') await loadEmotions();
        if (name === 'characters') await loadCharacters();
    }
    root.querySelectorAll('[data-tab]').forEach(b => b.onclick = run(() => tab(b.dataset.tab)));
    function changeLanguage() {
        el('lang').value = language();
        el('chat').reset();
        cursor = added = 0;
        el('progress').value = 0;
        el('log').textContent = '';
        el('start').disabled = !records.length;
        el('start').textContent = 'Bắt đầu nhập';
        el('filters').reset();
    }
    const onLanguageChanged = run(async () => {
        changeLanguage();
        // Resetting filters already refreshes the visible Hội thoại list.
        if (!root.querySelector('[data-panel=unanswered]').hidden) await loadUnanswered(0);
    });
    if (window.jQuery && window.jQuery.fn.select2) {
        window.jQuery(el('lang')).select2({
            theme: 'bootstrap-5', width: '100%', dropdownAutoWidth: true,
            minimumResultsForSearch: 0,
            language: {noResults: () => 'Không tìm thấy ngôn ngữ', searching: () => 'Đang tìm…'}
        }).on('change.chatbotLanguage', onLanguageChanged);
    } else {
        el('lang').addEventListener('change', onLanguageChanged);
    }

    const genderLabel = value => value == null || value === '' ? 'Không giới hạn'
        : String(value) === '0' ? 'Nam' : String(value) === '1' ? 'Nữ' : 'Mã cũ ' + value;
    function genderBadge(value) {
        const badge = node('span', genderLabel(value), 'badge rounded-pill px-2 py-1 fw-semibold');
        const code = value == null ? '' : String(value);
        const color = code === '0' ? ['#DCEFFF','#205680']
            : code === '1' ? ['#FCE3EC','#982F59'] : ['#E9ECEF','#495057'];
        badge.style.backgroundColor = color[0];
        badge.style.color = color[1];
        return badge;
    }
    function genderRoles(row) {
        const roles = node('span', '', 'd-inline-flex flex-wrap align-items-center gap-1');
        roles.append(node('span','Người dùng:'), genderBadge(row.sex_user),
            node('span','Nhân vật:','ms-2'), genderBadge(row.sex_character));
        return roles;
    }
    function setGender(select, value) {
        // A legacy code other than 0/1 must not silently change when editing another field.
        select.querySelectorAll('[data-legacy-gender]').forEach(o => o.remove());
        const code = value == null ? '' : String(value);
        if (code !== '' && !['0','1'].includes(code)) {
            const old = new Option(genderLabel(code), code);
            old.dataset.legacyGender = '1';
            select.append(old);
        }
        select.value = code;
    }
    function renderParentPreview(container, parent) {
        const preview = node('div', '', 'border border-secondary-subtle rounded p-3 my-2 bg-light text-break');
        preview.append(node('div', 'Câu cha #' + parent.id, 'fw-semibold mb-2'),
            genderRoles(parent),
            node('div', 'Câu người dùng: ' + (parent.keyword || '(Trống)'), 'fw-semibold mt-2'),
            node('div', 'Phản hồi: ' + (parent.message || '(Trống)'), 'mt-1'));
        if (parent.emotion_name) preview.append(node('small', 'Biểu cảm: ' + parent.emotion_name, 'text-muted'));
        container.replaceChildren(preview);
    }
    async function showParent(container, id, isCurrent = () => true) {
        const [parent] = await api('one', {id});
        if (!isCurrent()) return;
        if (!parent) {
            container.replaceChildren(node('div', 'Không tìm thấy câu cha #' + id + ' trong ngôn ngữ này.', 'alert alert-warning my-2'));
            return;
        }
        renderParentPreview(container, parent);
    }
    const parentInput = editor.elements.parent_id;
    const parentPreview = el('parent-preview'), parentView = el('view-parent');
    let parentViewRequest = 0;
    function resetParentPreview() {
        parentViewRequest++;
        parentPreview.hidden = true;
        parentPreview.replaceChildren();
        parentView.textContent = 'Xem';
        parentView.disabled = parentInput.disabled || !parentInput.value || !parentInput.validity.valid;
    }
    parentInput.addEventListener('input', resetParentPreview);
    parentView.onclick = async () => {
        if (!parentPreview.hidden) {
            resetParentPreview();
            return;
        }
        const id = parentInput.value;
        const request = ++parentViewRequest;
        const current = () => dialog.open && request === parentViewRequest && parentInput.value === id;
        parentView.textContent = 'Ẩn';
        parentPreview.hidden = false;
        parentPreview.replaceChildren(node('div', 'Đang tải câu cha…', 'text-muted'));
        try {
            await showParent(parentPreview, id, current);
        } catch (error) {
            if (current()) parentPreview.replaceChildren(node('div', error.message, 'alert alert-danger'));
        }
    };
    async function edit(row = {}) {
        await loadEmotions();
        resetDraftAI();
        editor.reset();
        const values = {...row, key: row.keyword, msg: row.message};
        for (const input of editor.elements) {
            if (input.name && input.name !== 'unlink') {
                const value = values[input.name] ?? '';
                if (input.hasAttribute('data-gender-select')) setGender(input, value);
                else input.value = value;
            }
        }
        editor.elements.parent_id.disabled = false;
        resetParentPreview();
        el('title').textContent = (row.id ? 'Sửa phản hồi #' + row.id : 'Thêm hội thoại') + ' · ' + language();
        el('source').textContent = row.parent_import_id ? 'Mã cha gốc: ' + row.parent_import_id : '';
        el('error').hidden = true;
        dialog.showModal();
        editor.elements[row.keyword ? 'msg' : 'key'].focus();
    }
    el('new').onclick = run(() => edit());
    el('close').onclick = () => dialog.close();
    editor.elements.unlink.onchange = e => {
        editor.elements.parent_id.disabled = e.target.checked;
        resetParentPreview();
    };
    editor.onsubmit = run(async e => {
        if (generateAI.disabled) return;
        const item = formData(editor);
        item.key = item.key.normalize();
        editor.querySelectorAll('button').forEach(b => b.disabled = true);
        let result;
        try {
            result = await api('save', {item});
        } finally {
            editor.querySelectorAll('button').forEach(b => b.disabled = false);
        }
        dialog.close();
        notify('Đã lưu phản hồi #' + result.id);
        if (e.submitter?.value === 'more') await edit({keyword:item.key, parent_id:item.parent_id});
        if (!root.querySelector('[data-panel=list]').hidden) await list(item.id ? page : 0, result.qid);
        if (!root.querySelector('[data-panel=overview]').hidden) await stats();
        if (!root.querySelector('[data-panel=unanswered]').hidden) await loadUnanswered(unansweredPage);
    });

    function answer(row) {
        const box = node('div', '', 'border-start border-3 ps-3 py-2 my-2 text-break');
        const actions = node('div', '', 'd-flex flex-wrap gap-2 mt-2');
        const branch = node('div', '');
        const meta = [];
        if (Number(row.limit_level) !== 4) meta.push('Chưa dùng trong app');
        if (row.emotion_name) meta.push('CarrotChatbot: ' + row.emotion_name);
        if (row.match_type === 'similar') meta.push('Khớp gần đúng: ' + Math.round(row.match_score * 100) + '%');
        if (row.match_type === 'normalized') meta.push('Khớp chuẩn hóa');
        if (row.source_lang && row.source_lang !== language()) meta.push('Ngôn ngữ gốc: ' + row.source_lang);
        if (row.parent_id) meta.push('Cha #' + row.parent_id);
        else if (row.parent_import_id) meta.push('Chưa nối cha: ' + row.parent_import_id);
        const summary = node('small', '', 'text-muted d-flex flex-wrap align-items-center gap-2');
        summary.append(node('span','#' + row.id), genderRoles(row));
        if (meta.length) summary.append(node('span',meta.join(' · ')));
        box.append(summary, node('div', row.message || '(Trống)', 'mt-1'));
        if (row.reports && row.reports !== '[]') {
            const details = node('details', '', 'small mt-2');
            details.append(node('summary', 'Báo cáo từ dữ liệu gốc'),
                node('pre', JSON.stringify(JSON.parse(row.reports), null, 2), 'text-wrap text-break'));
            box.append(details);
        }
        const parentBox = node('div', '');
        if (row.parent_id) {
            const view = button('Xem cha', async () => {
                if (parentBox.childElementCount) {
                    parentBox.replaceChildren();
                    view.textContent = 'Xem cha';
                    return;
                }
                view.disabled = true;
                try {
                    await showParent(parentBox, row.parent_id);
                    view.textContent = 'Ẩn câu cha';
                } finally {
                    view.disabled = false;
                }
            }, 'outline-secondary');
            actions.append(view);
        }
        actions.append(button('Sửa', () => edit(row)), button('+ Nối tiếp', () => edit({parent_id:row.id, sex_user:row.sex_user, sex_character:row.sex_character})));
        if (Number(row.children)) {
            actions.append(button('Câu con (' + row.children + ')', async () => {
                if (branch.childElementCount) return branch.replaceChildren();
                await loadAnswers(branch, 'children', row.id);
            }));
        }
        actions.append(button('Xóa', async () => {
            if (!confirm('Xóa phản hồi #' + row.id + '?')) return;
            await api('delete', {id:row.id});
            if (el('messages').contains(box)) {
                el('chat').reset();
            } else {
                await list(page, row.question_id);
            }
            notify('Đã xóa phản hồi #' + row.id);
        }, 'outline-danger'));
        box.append(actions, parentBox, branch);
        return box;
    }
    async function loadAnswers(box, op, id, after = 0) {
        const rows = await api(op, {...(op === 'answers' ? filters : {}), id, after});
        for (const row of rows.slice(0, 50)) {
            if (op === 'children') box.append(node('strong', row.keyword));
            box.append(answer(row));
        }
        if (rows.length > 50) {
            const more = button('Xem thêm', async () => {
                await loadAnswers(box, op, id, rows[49].id);
                more.remove();
            });
            box.append(more);
        }
    }
    async function list(nextPage, expand) {
        const number = ++requestNumber;
        const rows = await api('list', {...filters, page:nextPage});
        if (number !== requestNumber) return;
        if (!rows.length && nextPage) return list(nextPage - 1);
        page = nextPage;
        el('prev').disabled = !page;
        el('next').disabled = rows.length <= 25;
        el('page').textContent = 'Trang ' + (page + 1);
        el('results').replaceChildren();
        if (!rows.length) el('results').append(node('p', 'Không có hội thoại phù hợp.', 'py-3'));
        for (const row of rows.slice(0, 25)) {
            const group = node('details', '', 'border-bottom py-3 text-break');
            const title = node('summary', row.keyword || '(Câu trống)', 'fw-semibold');
            title.append(node('span', row.matches + ' phản hồi', 'badge text-bg-light ms-2'));
            const contents = node('div', '');
            group.append(title, button('+ Thêm phản hồi', () => edit({keyword:row.keyword}), 'link'), contents);
            group.ontoggle = run(async () => {
                if (group.open && !contents.childElementCount) await loadAnswers(contents, 'answers', row.id);
            });
            el('results').append(group);
            if (Number(expand) === Number(row.id)) group.open = true;
        }
    }
    el('filters').onsubmit = run(() => {
        filters = formData(el('filters'));
        filters.search = filters.search.normalize();
        return list(0);
    });
    el('filters').onreset = () => {
        filters = {};
        el('results').replaceChildren();
        if (!root.querySelector('[data-panel=list]').hidden) run(() => list(0))();
    };
    el('prev').onclick = run(() => list(page - 1));
    el('next').onclick = run(() => list(page + 1));

    el('file').onchange = run(async e => {
        notify();
        records = [];
        el('start').disabled = true;
        el('preview').textContent = '';
        el('log').textContent = '';
        const file = e.target.files[0];
        if (!file) return;
        const data = JSON.parse(await file.text());
        if (file !== el('file').files[0]) return;
        if (!Array.isArray(data?.all_item) || !data.all_item.length) throw Error('Không có mảng all_item hoặc file rỗng.');
        const match = file.name.match(/^chat-([a-z]{2,3}(?:[-_][a-z0-9]{2,8})?)\.json$/i);
        if (match) selectLanguage(match[1]);
        changeLanguage();
        let missing = 0, parents = 0;
        for (const [i, item] of data.all_item.entries()) {
            if (!item || !String(item.id_import ?? item.id ?? '').trim() ||
                typeof (item.key ?? '') !== 'string' || typeof (item.msg ?? '') !== 'string') {
                throw Error('Kiểm tra ID, key và msg của bản ghi số ' + (i + 1));
            }
            item.key = (item.key ?? '').normalize();
            if (!item.lang) missing++;
            if (item.pater) parents++;
        }
        records = data.all_item;
        el('preview').textContent = count(records.length) + ' phản hồi · ' + count(parents) + ' có cha · ' +
            count(missing) + ' thiếu ngôn ngữ\n' + records.slice(0, 3).map(r => r.key + ' → ' + (r.msg || '')).join('\n');
        el('progress').max = records.length;
        el('start').disabled = false;
    });
    async function link() {
        const summary = await api('link');
        el('log').textContent = language() + ' · ' + count(summary.total) + ' phản hồi · ' +
            count(summary.linked) + ' đã nối cha · ' + count(summary.unresolved) + ' chưa nối';
    }
    el('link').onclick = run(link);
    el('pause').onclick = () => paused = true;
    el('start').onclick = run(async () => {
        if (importing || !records.length) return;
        notify();
        const mismatch = records.filter(r => r.lang && String(r.lang).toLowerCase() !== language()).length;
        if (mismatch) throw Error(count(mismatch) + ' dòng có mã ngôn ngữ khác. Hãy kiểm tra file hoặc chọn đúng ngôn ngữ trước khi nhập.');
        if (!cursor && !confirm('Nhập ' + count(records.length) + ' phản hồi vào ' + language() + '?')) return;
        importing = true;
        paused = false;
        const locked = ['file','start','link','export','lang','new'].map(el).concat([...root.querySelectorAll('[data-tab]')]);
        locked.forEach(b => b.disabled = true);
        el('pause').disabled = false;
        try {
            while (cursor < records.length && !paused) {
                const items = records.slice(cursor, cursor + 300);
                el('log').textContent = 'Đang nhập ' + count(cursor + 1) + '–' + count(cursor + items.length) + ' / ' + count(records.length);
                const result = await api('import', {items});
                added += result.added;
                cursor += items.length;
                el('progress').value = cursor;
            }
            if (cursor === records.length) {
                el('log').textContent = 'Đang nối hội thoại…';
                await link();
                notify('Đã thêm ' + count(added) + ' phản hồi, bỏ qua ' + count(cursor - added) + ' bản ghi trùng.');
            } else {
                el('log').textContent = 'Tạm dừng sau ' + count(cursor) + ' phản hồi.';
            }
        } finally {
            importing = false;
            locked.forEach(b => b.disabled = false);
            el('pause').disabled = true;
            el('start').textContent = cursor === records.length ? 'Đã gửi hết dữ liệu' : 'Tiếp tục nhập';
            el('start').disabled = cursor === records.length;
        }
    });
    el('export').onclick = run(async () => {
        const lang = language();
        const blob = await api('export');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'chat-' + lang + '.json';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 30000);
    });

    el('chat').onreset = () => {
        previous = 0;
        el('messages').replaceChildren();
    };
    el('chat').querySelectorAll('select').forEach(s => s.onchange = () => previous = 0);
    el('chat').onsubmit = run(async () => {
        const form = el('chat');
        const input = formData(form);
        input.key = input.key.normalize();
        const [row] = await api('test', {...input, parent:previous});
        const log = el('messages');
        log.append(node('div', input.key, 'text-end text-primary fw-semibold text-break my-2'));
        if (row) {
            previous = row.id;
            log.append(answer(row));
        } else {
            const parent = previous;
            log.append(button('Chưa có phản hồi phù hợp · Thêm câu này', () =>
                edit({...input, keyword:input.key, parent_id:parent || ''})));
        }
        form.elements.key.value = '';
        log.scrollTop = log.scrollHeight;
    });
    run(() => tab('overview'))();
})();
