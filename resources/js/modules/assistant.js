import { Modal, Offcanvas } from 'bootstrap';
import { requestJson, escapeHtml } from './http';

/**
 * AI Business Assistant page. Talks only to the app's own endpoints (the
 * OpenAI key never reaches the browser). Record changes appear as cards and
 * are saved only when the user presses Confirm.
 */

/** No connection at all (not an answer from the server). */
const isNetworkError = (error) => error instanceof TypeError || !navigator.onLine;

const friendly = (error) => {
    if (!isNetworkError(error)) return error.message;
    window.dispatchEvent(new Event('rst:assistant-offline'));
    return 'No internet connection. Try again when you are back online.';
};

const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
}));

/** Only links into this app are made clickable. */
const safeHref = (href) => {
    const url = href.replace(/&amp;/g, '&');
    return url.startsWith('/') && !url.startsWith('//') ? url : null;
};

function inline(text) {
    return text
        .replace(/`([^`]+)`/g, '<code>$1</code>')
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (m, label, href) => {
            const url = safeHref(href);
            return url ? `<a href="${escapeHtml(url)}">${label}</a>` : label;
        });
}

/** A small, safe Markdown subset: paragraphs, lists, tables, headings, bold, code, internal links. */
export function renderMarkdown(source) {
    const lines = escapeHtml(source || '').split('\n');
    const html = [];
    let i = 0;

    while (i < lines.length) {
        const line = lines[i];
        const trimmed = line.trim();

        if (!trimmed) { i++; continue; }

        if (/^\|.*\|$/.test(trimmed)) {
            const rows = [];
            while (i < lines.length && /^\|.*\|$/.test(lines[i].trim())) rows.push(lines[i++].trim());
            const cells = (row) => row.slice(1, -1).split('|').map((c) => c.trim());
            const body = rows.filter((r) => !/^\|[\s:|-]+\|$/.test(r));
            const [head, ...rest] = body;
            if (!head) continue;
            html.push('<div class="table-responsive"><table class="table table-sm assistant-table"><thead><tr>'
                + cells(head).map((c) => `<th>${inline(c)}</th>`).join('') + '</tr></thead><tbody>'
                + rest.map((r) => '<tr>' + cells(r).map((c) => `<td>${inline(c)}</td>`).join('') + '</tr>').join('')
                + '</tbody></table></div>');
            continue;
        }

        if (/^#{1,4}\s/.test(trimmed)) {
            html.push(`<p class="assistant-heading">${inline(trimmed.replace(/^#+\s*/, ''))}</p>`);
            i++;
            continue;
        }

        if (/^([-*•]|\d+[.)])\s+/.test(trimmed)) {
            const ordered = /^\d/.test(trimmed);
            const items = [];
            while (i < lines.length && /^\s*([-*•]|\d+[.)])\s+/.test(lines[i])) {
                const indent = /^\s{2,}/.test(lines[i]);
                items.push(`<li${indent ? ' class="nested"' : ''}>${inline(lines[i].trim().replace(/^([-*•]|\d+[.)])\s+/, ''))}</li>`);
                i++;
            }
            html.push(`<${ordered ? 'ol' : 'ul'}>${items.join('')}</${ordered ? 'ol' : 'ul'}>`);
            continue;
        }

        const para = [];
        while (i < lines.length && lines[i].trim() && !/^(\||#{1,4}\s|[-*•]\s|\d+[.)]\s)/.test(lines[i].trim())) para.push(inline(lines[i++].trim()));
        html.push(`<p>${para.join('<br>')}</p>`);
    }

    return html.join('');
}

export function initAssistant() {
    const root = document.querySelector('[data-assistant]');
    if (!root) return;

    const api = JSON.parse(root.dataset.endpoints);
    const url = (name, id) => api[name].replace('__ID__', encodeURIComponent(id));
    const $ = (sel) => root.querySelector(sel);
    const scroll = $('[data-scroll]');
    const list = $('[data-messages]');
    const welcome = $('[data-welcome]');
    const form = $('[data-composer]');
    const input = $('[data-input]');
    const sendBtn = $('[data-send]');
    const title = $('[data-chat-title]');
    const chatList = $('[data-chat-list]');
    const drawer = document.getElementById('assistantChats');

    let conversation = null;
    let busy = false;

    const toBottom = () => requestAnimationFrame(() => { scroll.scrollTop = scroll.scrollHeight; });
    const setBusy = (value) => {
        busy = value;
        sendBtn.disabled = value || input.disabled;
        root.classList.toggle('is-busy', value);
    };
    const closeDrawer = () => {
        if (window.matchMedia('(max-width: 991.98px)').matches) Offcanvas.getInstance(drawer)?.hide();
    };
    const setUrl = (id) => {
        const target = id ? `${api.page}?c=${encodeURIComponent(id)}` : api.page;
        if (location.pathname + location.search !== new URL(target, location.origin).pathname + new URL(target, location.origin).search) {
            history.replaceState(null, '', target);
        }
    };
    const highlight = () => chatList.querySelectorAll('[data-chat-id]').forEach((el) => el.classList.toggle('active', el.dataset.chatId === conversation));

    // ---- rendering

    function card(action) {
        const el = document.createElement('div');
        el.className = `assistant-card is-${action.status}`;
        el.dataset.actionId = action.id;
        const rows = (action.rows || []).map(([label, value]) => `<div class="assistant-card-row"><span>${escapeHtml(label)}</span><span>${escapeHtml(value)}</span></div>`).join('');
        const footer = {
            pending: `<button type="button" class="btn btn-primary btn-sm" data-confirm-action><i class="bi bi-check2 me-1"></i>Confirm</button>
                      <button type="button" class="btn btn-light btn-sm" data-cancel-action>Cancel</button>`,
            done: `<span class="assistant-card-state text-success"><i class="bi bi-check-circle-fill me-1"></i>Saved${action.result?.reference ? ' · ' + escapeHtml(action.result.reference) : ''}</span>
                   ${action.result?.url && safeHref(action.result.url) ? `<a class="btn btn-light btn-sm" href="${escapeHtml(action.result.url)}">Open</a>` : ''}`,
            cancelled: '<span class="assistant-card-state text-muted"><i class="bi bi-x-circle me-1"></i>Cancelled</span>',
            expired: '<span class="assistant-card-state text-muted"><i class="bi bi-clock-history me-1"></i>Expired — ask again if needed</span>',
            failed: `<span class="assistant-card-state text-danger"><i class="bi bi-exclamation-octagon me-1"></i>Not saved</span>`,
        }[action.status] || '';
        el.innerHTML = `<div class="assistant-card-title"><i class="bi bi-ui-checks me-2"></i>${escapeHtml(action.title)}</div>
            <div class="assistant-card-rows">${rows}</div>
            ${action.status === 'failed' && action.error ? `<div class="assistant-card-error">${escapeHtml(action.error)}</div>` : ''}
            <div class="assistant-card-actions">${footer}</div>`;
        return el;
    }

    function message(m) {
        const el = document.createElement('div');
        el.className = `assistant-msg role-${m.role}${m.error ? ' is-error' : ''}${m.notice ? ' notice-' + m.notice : ''}`;
        if (m.id) el.dataset.messageId = m.id;
        const body = m.role === 'user'
            ? `<p>${escapeHtml(m.content).replace(/\n/g, '<br>')}</p>`
            : renderMarkdown(m.content);
        const icon = m.error ? '<i class="bi bi-exclamation-triangle me-1"></i>' : (m.notice === 'success' ? '<i class="bi bi-check-circle-fill me-1"></i>' : '');
        el.innerHTML = `<div class="assistant-bubble">${icon && m.role !== 'user' ? `<div class="assistant-notice">${icon}</div>` : ''}${body}</div>`;

        const bubble = el.querySelector('.assistant-bubble');
        const extras = [];
        (m.links || []).forEach((l) => {
            const href = safeHref(l.url || '');
            if (href) extras.push(`<a class="btn btn-light btn-sm" href="${escapeHtml(href)}"><i class="bi bi-box-arrow-up-right me-1"></i>${escapeHtml(l.label)}</a>`);
        });
        (m.attachments || []).forEach((a) => {
            const href = safeHref(a.url || '');
            if (href) extras.push(`<a class="assistant-attachment" href="${escapeHtml(href)}" data-pdf-export><i class="bi bi-file-earmark-pdf"></i><span>${escapeHtml(a.label)}</span><i class="bi bi-download ms-auto"></i></a>`);
        });
        if (extras.length) bubble.insertAdjacentHTML('beforeend', `<div class="assistant-extras">${extras.join('')}</div>`);
        (m.actions || []).forEach((a) => bubble.appendChild(card(a)));
        if (m.time) bubble.insertAdjacentHTML('beforeend', `<div class="assistant-time">${escapeHtml(m.time)}</div>`);
        return el;
    }

    function append(messages) {
        messages.forEach((m) => list.appendChild(message(m)));
        welcome.hidden = list.children.length > 0;
        toBottom();
    }

    function typing() {
        const el = document.createElement('div');
        el.className = 'assistant-msg role-assistant typing';
        el.innerHTML = '<div class="assistant-bubble"><span class="assistant-dots"><i></i><i></i><i></i></span><span class="text-muted small ms-2">Working on it…</span></div>';
        list.appendChild(el);
        toBottom();
        return el;
    }

    function chatItem(c) {
        const el = document.createElement('div');
        el.className = 'assistant-chat-item';
        el.dataset.chatId = c.id;
        el.innerHTML = `<button type="button" class="assistant-chat-open" data-open-chat="${escapeHtml(c.id)}"><span class="text-truncate">${escapeHtml(c.title)}</span><small>${escapeHtml(c.updated || '')}</small></button>
            <button type="button" class="assistant-chat-delete" data-delete-chat="${escapeHtml(c.id)}" aria-label="Delete chat" title="Delete chat"><i class="bi bi-trash3"></i></button>`;
        return el;
    }

    function upsertChat(c) {
        chatList.querySelector(`[data-chat-id="${CSS.escape(c.id)}"]`)?.remove();
        chatList.querySelector('[data-chats-empty]')?.remove();
        chatList.prepend(chatItem(c));
        highlight();
    }

    // ---- actions

    function newChat() {
        conversation = null;
        list.innerHTML = '';
        welcome.hidden = false;
        title.textContent = 'New chat';
        setUrl(null);
        highlight();
        closeDrawer();
        input.focus();
    }

    async function openChat(id) {
        closeDrawer();
        if (busy) return;
        list.innerHTML = '';
        welcome.hidden = true;
        const wait = typing();
        try {
            const data = await requestJson(url('show', id));
            conversation = data.conversation.id;
            title.textContent = data.conversation.title;
            wait.remove();
            append(data.messages);
            setUrl(conversation);
            highlight();
        } catch (error) {
            wait.remove();
            if (error.status === 404) {
                window.appToast?.('That chat no longer exists.', 'warning');
                newChat();
            } else {
                append([{ role: 'assistant', content: friendly(error), error: true }]);
            }
        }
    }

    function confirmDialog(titleText, text) {
        const modalEl = document.getElementById('confirmModal');
        if (!modalEl) return Promise.resolve(window.confirm(text));
        modalEl.querySelector('[data-confirm-title]').textContent = titleText;
        modalEl.querySelector('[data-confirm-message]').textContent = text;
        const modal = Modal.getOrCreateInstance(modalEl);
        return new Promise((resolve) => {
            let ok = false;
            const okBtn = modalEl.querySelector('[data-confirm-ok]');
            const onOk = () => { ok = true; modal.hide(); };
            okBtn.addEventListener('click', onOk, { once: true });
            modalEl.addEventListener('hidden.bs.modal', () => { okBtn.removeEventListener('click', onOk); resolve(ok); }, { once: true });
            modal.show();
        });
    }

    async function deleteChat(id) {
        if (!(await confirmDialog('Delete this chat?', 'The conversation is removed for you. Records it created stay in the system.'))) return;
        try {
            await requestJson(url('destroy', id), { method: 'DELETE' });
            chatList.querySelector(`[data-chat-id="${CSS.escape(id)}"]`)?.remove();
            if (!chatList.querySelector('[data-chat-id]')) chatList.innerHTML = '<p class="assistant-chats-empty" data-chats-empty>No chats yet.</p>';
            if (conversation === id) newChat();
        } catch (error) {
            window.appToast?.(friendly(error), 'danger');
        }
    }

    async function send(text, clientId = uuid(), retryEl = null) {
        if (busy || !text.trim()) return;
        setBusy(true);
        welcome.hidden = true;
        const mine = retryEl || message({ role: 'user', content: text });
        mine.classList.remove('is-failed');
        mine.querySelector('.assistant-retry')?.remove();
        if (!retryEl) list.appendChild(mine);
        const wait = typing();

        try {
            const data = await requestJson(api.send, { method: 'POST', body: { message: text, conversation, client_id: clientId } });
            wait.remove();
            mine.remove();
            conversation = data.conversation.id;
            title.textContent = data.conversation.title;
            append(data.messages);
            upsertChat(data.conversation);
            setUrl(conversation);
        } catch (error) {
            wait.remove();
            mine.classList.add('is-failed');
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'assistant-retry';
            retry.innerHTML = `<i class="bi bi-arrow-clockwise me-1"></i>Not sent: ${escapeHtml(friendly(error))} <u>Try again</u>`;
            retry.addEventListener('click', () => send(text, clientId, mine));
            mine.appendChild(retry);
            toBottom();
        } finally {
            setBusy(false);
        }
    }

    /** After a confirmation the assistant continues with the rest of the request (e.g. the sample after its new mill). */
    async function carryOn(continueUrl) {
        setBusy(true);
        const wait = typing();
        try {
            const data = await requestJson(continueUrl, { method: 'POST' });
            if (data.message) append([data.message]);
        } catch { /* the confirmation itself is saved; nothing else to show */ } finally {
            wait.remove();
            setBusy(false);
        }
    }

    async function useCard(button, kind) {
        const cardEl = button.closest('[data-action-id]');
        cardEl.querySelectorAll('button').forEach((b) => { b.disabled = true; });
        if (kind === 'confirm') button.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
        try {
            const data = await requestJson(url(kind, cardEl.dataset.actionId), { method: 'POST' });
            cardEl.replaceWith(card(data.card));
            if (data.message) append([data.message]);
            if (data.continue) await carryOn(data.continue);
        } catch (error) {
            cardEl.querySelectorAll('button').forEach((b) => { b.disabled = false; });
            if (kind === 'confirm') button.innerHTML = '<i class="bi bi-check2 me-1"></i>Confirm';
            window.appToast?.(friendly(error), 'danger');
        }
    }

    // ---- events

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const text = input.value.trim();
        if (!text || busy) return;
        input.value = '';
        input.style.height = '';
        send(text);
    });

    input.addEventListener('keydown', (event) => {
        // Enter sends on computers; on phones Enter adds a new line and the button sends.
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !window.matchMedia('(pointer: coarse)').matches) {
            event.preventDefault();
            form.requestSubmit();
        }
    });
    input.addEventListener('input', () => {
        input.style.height = 'auto';
        input.style.height = `${Math.min(input.scrollHeight, 180)}px`;
    });

    root.addEventListener('click', (event) => {
        const t = event.target;
        const suggestion = t.closest('[data-suggestion]');
        if (suggestion) { send(suggestion.dataset.suggestion); return; }
        if (t.closest('[data-new-chat]')) { newChat(); return; }
        const open = t.closest('[data-open-chat]');
        if (open) { openChat(open.dataset.openChat); return; }
        const del = t.closest('[data-delete-chat]');
        if (del) { deleteChat(del.dataset.deleteChat); return; }
        const confirmBtn = t.closest('[data-confirm-action]');
        if (confirmBtn) { useCard(confirmBtn, 'confirm'); return; }
        const cancelBtn = t.closest('[data-cancel-action]');
        if (cancelBtn) useCard(cancelBtn, 'cancel');
    });

    initVoice({ root, api, form, setBusy, isBusy: () => busy, send });
    initConnection(root);

    if (root.dataset.initial) openChat(root.dataset.initial);
    else if (!input.disabled && window.matchMedia('(pointer: fine)').matches) input.focus();
}

/**
 * Voice messages: record with the microphone, the server turns the speech into
 * text (OpenAI), and the text is sent like a typed message. Works in English,
 * Urdu and both mixed.
 */
function initVoice({ root, api, form, setBusy, isBusy, send }) {
    const button = root.querySelector('[data-voice]');
    const bar = root.querySelector('[data-recording]');
    if (!button || !bar || !api.voice) return;
    if (!navigator.mediaDevices?.getUserMedia || typeof window.MediaRecorder !== 'function') return; // old browser: typing only
    button.hidden = false;

    const timeEl = bar.querySelector('[data-rec-time]');
    const label = bar.querySelector('[data-rec-label]');
    const maxSeconds = 120;
    let recorder = null;
    let stream = null;
    let chunks = [];
    let started = 0;
    let timer = null;
    let cancelled = false;

    const pickType = () => ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus']
        .find((t) => MediaRecorder.isTypeSupported?.(t)) || '';
    const showBar = (on) => {
        bar.hidden = !on;
        form.classList.toggle('is-recording', on);
    };
    const stopTracks = () => { stream?.getTracks().forEach((t) => t.stop()); stream = null; };
    const tick = () => {
        const s = Math.floor((Date.now() - started) / 1000);
        timeEl.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
        if (s >= maxSeconds) recorder?.state === 'recording' && recorder.stop();
    };

    async function start() {
        if (isBusy() || recorder) return;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
        } catch (error) {
            window.appToast?.(error?.name === 'NotAllowedError'
                ? 'Microphone permission is off. Allow the microphone for this site in the browser settings, then try again.'
                : 'The microphone could not be started on this device.', 'warning');
            return;
        }
        const type = pickType();
        recorder = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
        chunks = [];
        cancelled = false;
        recorder.ondataavailable = (e) => { if (e.data?.size) chunks.push(e.data); };
        recorder.onstop = finish;
        recorder.start(250);
        started = Date.now();
        timeEl.textContent = '0:00';
        label.textContent = 'Listening… speak in English or Urdu';
        timer = setInterval(tick, 250);
        showBar(true);
    }

    async function finish() {
        clearInterval(timer);
        stopTracks();
        const seconds = (Date.now() - started) / 1000;
        const type = recorder?.mimeType || chunks[0]?.type || 'audio/webm';
        recorder = null;
        if (cancelled || seconds < 0.6 || !chunks.length) { showBar(false); return; }

        const blob = new Blob(chunks, { type });
        const ext = type.includes('mp4') ? 'm4a' : type.includes('ogg') ? 'ogg' : 'webm';
        const body = new FormData();
        body.append('audio', blob, `voice.${ext}`);
        body.append('seconds', seconds.toFixed(1));

        label.textContent = 'Turning your voice into text…';
        bar.querySelectorAll('button').forEach((b) => { b.disabled = true; });
        setBusy(true);
        try {
            const data = await requestJson(api.voice, { method: 'POST', body });
            setBusy(false);
            showBar(false);
            await send(data.text);
        } catch (error) {
            setBusy(false);
            showBar(false);
            window.appToast?.(friendly(error), 'danger');
        } finally {
            bar.querySelectorAll('button').forEach((b) => { b.disabled = false; });
        }
    }

    button.addEventListener('click', start);
    bar.querySelector('[data-rec-stop]').addEventListener('click', () => recorder?.state === 'recording' && recorder.stop());
    bar.querySelector('[data-rec-cancel]').addEventListener('click', () => {
        cancelled = true;
        if (recorder?.state === 'recording') recorder.stop(); else showBar(false);
    });
}

/** Banner and disabled typing while there is no internet; back to normal when it returns. */
function initConnection(root) {
    const banner = root.querySelector('[data-offline-banner]');
    const controls = root.querySelectorAll('[data-input], [data-send], [data-voice], [data-suggestion]');
    if (!banner) return;
    const configured = !root.querySelector('[data-input]')?.disabled;

    const set = (offline) => {
        banner.hidden = !offline;
        root.classList.toggle('is-offline', offline);
        if (configured) controls.forEach((el) => { el.disabled = offline; });
    };
    window.addEventListener('offline', () => set(true));
    window.addEventListener('online', () => set(false));
    window.addEventListener('rst:assistant-offline', () => set(true));
    if (!navigator.onLine) set(true);
}
