const sampleEvents = [
    { id: 'noel', day: '12', month: 'DÉC', title: 'Marché de Noël du campus', category: 'atelier', categoryLabel: 'VIE DU CAMPUS', time: '12:00 — 18:00', place: 'Parvis de l’école', points: 20 },
    { id: 'quiz', day: '15', month: 'DÉC', title: 'Quiz night : spécial pop culture', category: 'soiree', categoryLabel: 'SOIRÉE', time: '18:30 — 21:00', place: 'Cafétéria · places limitées', points: 30 },
    { id: 'cyber', day: '17', month: 'DÉC', title: 'Atelier : protéger ses comptes', category: 'atelier', categoryLabel: 'ATELIER CYBER', time: '12:30 — 13:30', place: 'Salle B204', points: 20 },
    { id: 'volley', day: '19', month: 'DÉC', title: 'Tournoi de volley inter-promos', category: 'sport', categoryLabel: 'SPORT', time: '14:00 — 17:00', place: 'Gymnase du campus', points: 30 },
];
const events = Array.isArray(window.BDE_EVENTS) && window.BDE_EVENTS.length > 0
    ? window.BDE_EVENTS
    : sampleEvents;

const joinedEvents = new Set(JSON.parse(localStorage.getItem('bde-joined-events') || '[]'));
let activeEventFilter = 'all';
let activeNewsFilter = 'all';
let activeNewsQuery = '';
let newsSearchTimer = null;
let newsRequestSequence = 0;

function showToast(message) {
    const toast = document.querySelector('#toast');
    toast.textContent = message;
    toast.classList.add('is-visible');
    window.clearTimeout(showToast.timer);
    showToast.timer = window.setTimeout(() => toast.classList.remove('is-visible'), 2600);
}

function renderEvents() {
    const list = document.querySelector('#event-list');
    const visibleEvents = events.filter((event) => activeEventFilter === 'all' || event.category === activeEventFilter);
    list.replaceChildren();
    visibleEvents.forEach((event) => {
        const row = document.createElement('article');
        row.className = 'event-row';
        const date = document.createElement('div');
        date.className = 'event-date';
        date.innerHTML = `<b>${event.day}</b><span>${event.month}</span>`;
        const thumbnail = document.createElement('div');
        thumbnail.className = 'event-thumbnail';
        if (event.image) {
            const image = document.createElement('img');
            image.src = event.image;
            image.alt = '';
            image.loading = 'lazy';
            thumbnail.append(image);
        }
        const info = document.createElement('div');
        info.className = 'event-info';
        const category = document.createElement('p');
        category.className = 'event-category';
        category.textContent = event.categoryLabel;
        const title = document.createElement('h3');
        title.textContent = event.title;
        const detail = document.createElement('p');
        detail.textContent = `${event.time} · ${event.place}`;
        info.append(category, title, detail);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = `join-button${joinedEvents.has(event.id) ? ' is-joined' : ''}`;
        button.textContent = joinedEvents.has(event.id) ? 'Inscrit·e ✓' : 'Participer';
        button.setAttribute('aria-pressed', String(joinedEvents.has(event.id)));
        button.addEventListener('click', () => {
            if (window.BDE_ROLE === 'invite') {
                showToast('Connecte-toi avec un compte étudiant pour participer.');
                return;
            }
            toggleEvent(event);
        });
        row.append(date, thumbnail, info, button);
        list.append(row);
    });
}

function toggleEvent(event) {
    if (joinedEvents.has(event.id)) {
        joinedEvents.delete(event.id);
        showToast('Inscription annulée.');
    } else {
        joinedEvents.add(event.id);
        showToast(`Tu es inscrit·e à « ${event.title} » !`);
    }
    localStorage.setItem('bde-joined-events', JSON.stringify([...joinedEvents]));
    renderEvents();
    renderProfile();
}

function renderProfile() {
    if (!document.querySelector('#points-total')) return;
    const total = Number(document.querySelector('#points-total').textContent) || 0;
    document.querySelector('#points-next').textContent = Math.max(0, 200 - total);
    document.querySelector('#points-progress').style.width = `${Math.min(100, total / 2)}%`;
    const activities = [
        { title: 'Forum des associations', detail: 'Participation confirmée · 18 sept.', points: '+70 pts' },
        { title: 'Accueil des premières années', detail: 'Participation confirmée · 04 sept.', points: '+50 pts' },
    ];
    const list = document.querySelector('#activity-list');
    list.replaceChildren();
    activities.slice(0, 4).forEach((activity) => {
        const row = document.createElement('article');
        row.className = 'activity-row';
        const symbol = document.createElement('span');
        symbol.className = 'activity-symbol';
        symbol.textContent = '✓';
        const copy = document.createElement('div');
        copy.className = 'activity-copy';
        const title = document.createElement('strong');
        title.textContent = activity.title;
        const detail = document.createElement('span');
        detail.textContent = activity.detail;
        copy.append(title, detail);
        const points = document.createElement('span');
        points.className = 'activity-points';
        points.textContent = activity.points;
        row.append(symbol, copy, points);
        list.append(row);
    });
}

async function renderNews() {
    const list = document.querySelector('#news-list');
    const status = document.querySelector('#news-status');
    const updated = document.querySelector('#news-updated');
    if (!list || !status) return;

    const requestSequence = ++newsRequestSequence;

    list.replaceChildren();
    status.textContent = 'Recherche des articles récents…';
    status.hidden = false;
    updated.textContent = '';

    const url = new URL('api/veille.php', window.location.href);
    url.searchParams.set('category', activeNewsFilter);
    if (activeNewsQuery) url.searchParams.set('q', activeNewsQuery);

    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        const payload = await response.json();
        if (requestSequence !== newsRequestSequence) return;
        if (!response.ok) throw new Error(payload.error || 'La recherche est momentanément indisponible.');

        status.hidden = false;
        status.textContent = `${payload.articles.length} article${payload.articles.length === 1 ? '' : 's'} trouvé${payload.articles.length === 1 ? '' : 's'} · publications des 6 derniers mois.`;
        const updatedTime = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit' }).format(new Date(payload.updatedAt));
        updated.textContent = payload.stale
            ? `Flux indisponible · derniers résultats du ${new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }).format(new Date(payload.updatedAt))}`
            : `${payload.cached ? 'Cache récent · ' : ''}Mise à jour ${updatedTime}`;
        if (!payload.articles.length) {
            status.textContent = 'Aucun article récent ne correspond à cette recherche.';
            status.hidden = false;
            return;
        }

        payload.articles.forEach((item) => {
            const article = document.createElement('article');
            article.className = 'news-item';
            const meta = document.createElement('div');
            meta.className = 'news-meta';
            const tag = document.createElement('span');
            tag.className = `news-tag${item.category === 'data' ? ' data-tag' : ''}`;
            tag.textContent = item.category === 'data' ? 'DATA' : item.category === 'cyber' ? 'CYBERSÉCURITÉ' : 'ACTUALITÉ NUMÉRIQUE';
            const source = document.createElement('span');
            source.textContent = item.source;
            const date = document.createElement('time');
            date.dateTime = item.publishedAt;
            date.textContent = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(item.publishedAt));
            meta.append(tag, source, date);

            const title = document.createElement('h2');
            title.textContent = item.title;
            article.append(meta, title);
            if (item.summary) {
                const summary = document.createElement('p');
                summary.textContent = item.summary;
                article.append(summary);
            }
            const link = document.createElement('a');
            link.className = 'news-link';
            link.href = item.url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = 'Lire sur L’Usine Digitale ↗';
            article.append(link);
            list.append(article);
        });
    } catch (error) {
        if (requestSequence !== newsRequestSequence) return;
        status.textContent = error.message || 'Impossible de charger les articles. Vérifie ta connexion puis réessaie.';
        status.hidden = false;
    }
}

const chatEndpoint = new URL('api/chat.php', window.location.href);
let chatContacts = [];
let activeChatContact = null;
let activeConversationId = null;
let lastChatMessageId = 0;
let chatRefreshTimer = null;
let chatInitialized = false;

async function chatFetch(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            ...(options.headers || {}),
            ...(options.method === 'POST' ? { 'Content-Type': 'application/json', 'X-BDE-CSRF': window.BDE_CSRF } : {}),
        },
    });
    const payload = await response.json();
    if (!response.ok) throw new Error(payload.error || 'Le chat est momentanément indisponible.');
    return payload;
}

function renderChatContacts() {
    const list = document.querySelector('#chat-contact-list');
    const select = document.querySelector('#chat-contact-select');
    if (!list || !select) return;
    list.replaceChildren();
    select.replaceChildren(new Option('Nouveau message…', ''));
    if (chatContacts.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'chat-empty';
        empty.textContent = 'Aucun autre compte actif pour le moment.';
        list.append(empty);
        return;
    }
    chatContacts.forEach((contact) => {
        const option = new Option(contact.full_name, String(contact.user_id));
        select.append(option);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = `chat-contact${Number(contact.user_id) === Number(activeChatContact?.user_id) ? ' is-active' : ''}`;
        const avatar = document.createElement('span');
        avatar.className = 'chat-avatar';
        avatar.textContent = contact.full_name.slice(0, 1).toLocaleUpperCase('fr-FR');
        const details = document.createElement('span');
        details.className = 'chat-contact-copy';
        const name = document.createElement('strong');
        name.textContent = contact.full_name;
        const role = document.createElement('small');
        role.textContent = contact.role === 'etudiant' ? 'Étudiant' : contact.role === 'admin' ? 'Administrateur' : 'Modérateur';
        details.append(name, role);
        button.append(avatar, details);
        button.addEventListener('click', () => openChatContact(contact));
        list.append(button);
    });
    if (activeChatContact) select.value = String(activeChatContact.user_id);
}

function renderChatMessage(message) {
    const list = document.querySelector('#chat-messages');
    if (!list) return;
    list.querySelector('.chat-empty')?.remove();
    const bubble = document.createElement('article');
    bubble.className = `chat-message${Number(message.sender_id) === Number(window.BDE_USER_ID) ? ' is-mine' : ''}`;
    const body = document.createElement('p');
    body.textContent = message.body;
    const footer = document.createElement('footer');
    const sender = document.createElement('span');
    sender.textContent = message.sender_name;
    const time = document.createElement('time');
    time.textContent = String(message.sent_at).slice(11, 16);
    footer.append(sender, time);
    bubble.append(body, footer);
    list.append(bubble);
    list.scrollTop = list.scrollHeight;
}

async function pollChatMessages() {
    if (!activeConversationId) return;
    const url = new URL(chatEndpoint);
    url.searchParams.set('action', 'messages');
    url.searchParams.set('conversation_id', String(activeConversationId));
    url.searchParams.set('after_id', String(lastChatMessageId));
    const payload = await chatFetch(url);
    payload.messages.forEach((message) => {
        renderChatMessage(message);
        lastChatMessageId = Math.max(lastChatMessageId, Number(message.id));
    });
}

async function loadChatContacts() {
    const payload = await chatFetch(chatEndpoint);
    chatContacts = payload.contacts;
    renderChatContacts();
}

async function openChatContact(contact) {
    try {
        let conversationId = Number(contact.conversation_id) || 0;
        if (!conversationId) {
            const payload = await chatFetch(chatEndpoint, {
                method: 'POST',
                body: JSON.stringify({ action: 'start', contact_id: Number(contact.user_id) }),
            });
            conversationId = Number(payload.conversation_id);
            contact.conversation_id = conversationId;
        }
        activeChatContact = contact;
        activeConversationId = conversationId;
        lastChatMessageId = 0;
        renderChatContacts();
        const header = document.querySelector('#chat-thread-header');
        header.replaceChildren();
        const avatar = document.createElement('span');
        avatar.className = 'chat-avatar';
        avatar.textContent = contact.full_name.slice(0, 1).toLocaleUpperCase('fr-FR');
        const details = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = contact.full_name;
        const state = document.createElement('span');
        state.textContent = 'Conversation privée';
        details.append(name, state);
        header.append(avatar, details);
        document.querySelector('#chat-messages').replaceChildren();
        document.querySelector('#chat-form').hidden = false;
        await pollChatMessages();
    } catch (error) {
        showToast(error.message);
    }
}

async function initChat() {
    if (window.BDE_ROLE === 'invite' || !document.querySelector('#chat-app')) return;
    if (!chatInitialized) {
        chatInitialized = true;
        document.querySelector('#chat-contact-select').addEventListener('change', (event) => {
            const contact = chatContacts.find((item) => String(item.user_id) === event.currentTarget.value);
            if (contact) openChatContact(contact);
        });
        document.querySelector('#chat-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            const input = document.querySelector('#chat-message-input');
            const body = input.value.trim();
            if (!body || !activeConversationId) return;
            const button = event.currentTarget.querySelector('button');
            button.disabled = true;
            try {
                await chatFetch(chatEndpoint, {
                    method: 'POST',
                    body: JSON.stringify({ action: 'send', conversation_id: activeConversationId, body }),
                });
                input.value = '';
                await pollChatMessages();
            } catch (error) {
                showToast(error.message);
            } finally {
                button.disabled = false;
                input.focus();
            }
        });
        document.querySelector('#chat-message-input').addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                document.querySelector('#chat-form').requestSubmit();
            }
        });
    }
    try {
        await loadChatContacts();
        if (chatRefreshTimer === null) {
            chatRefreshTimer = window.setInterval(() => {
                if (!document.querySelector('#view-messages')?.hidden) {
                    pollChatMessages().catch((error) => showToast(error.message));
                }
            }, 2500);
        }
    } catch (error) {
        showToast(error.message);
    }
}

function renderRequests() {}

function setAdminTab(name) {
    document.querySelectorAll('[data-admin-panel]').forEach((panel) => {
        const active = panel.dataset.adminPanel === name;
        panel.hidden = !active;
        panel.classList.toggle('is-active', active);
    });
    document.querySelectorAll('[data-admin-tab]').forEach((tab) => {
        const active = tab.dataset.adminTab === name;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', String(active));
    });
}

function setView(name) {
    document.querySelectorAll('.view').forEach((view) => {
        const active = view.id === `view-${name}`;
        view.hidden = !active;
        view.classList.toggle('is-visible', active);
    });
    document.querySelectorAll('[data-view]').forEach((button) => {
        const active = button.dataset.view === name;
        button.classList.toggle('is-active', active);
        if (button.classList.contains('bottom-link')) {
            if (active) button.setAttribute('aria-current', 'page');
            else button.removeAttribute('aria-current');
        }
    });
    if (name === 'rendezvous') renderRequests();
    if (name === 'messages') initChat();
    if (name === 'moderation') setAdminTab(window.BDE_INITIAL_ADMIN_TAB || 'events');
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

document.querySelectorAll('[data-view]').forEach((button) => button.addEventListener('click', () => setView(button.dataset.view)));
document.querySelectorAll('[data-filter]').forEach((button) => button.addEventListener('click', () => {
    activeEventFilter = button.dataset.filter;
    document.querySelectorAll('[data-filter]').forEach((filter) => {
        const selected = filter === button;
        filter.classList.toggle('is-selected', selected);
        filter.setAttribute('aria-pressed', String(selected));
    });
    renderEvents();
}));
document.querySelectorAll('[data-news-filter]').forEach((button) => button.addEventListener('click', () => {
    activeNewsFilter = button.dataset.newsFilter;
    document.querySelectorAll('[data-news-filter]').forEach((filter) => {
        const selected = filter === button;
        filter.classList.toggle('is-active', selected);
        filter.setAttribute('aria-selected', String(selected));
    });
    renderNews();
}));
document.querySelector('#news-search-form')?.addEventListener('submit', (event) => {
    event.preventDefault();
    window.clearTimeout(newsSearchTimer);
    activeNewsQuery = document.querySelector('#news-search-input').value.trim();
    renderNews();
});
document.querySelector('#news-search-input')?.addEventListener('input', (event) => {
    const query = event.currentTarget.value.trim();
    window.clearTimeout(newsSearchTimer);
    newsSearchTimer = window.setTimeout(() => {
        activeNewsQuery = query;
        renderNews();
    }, 450);
});
document.querySelectorAll('button[data-event-category]').forEach((button) => button.addEventListener('click', () => {
    document.querySelectorAll('button[data-event-category]').forEach((filter) => {
        const selected = filter === button;
        filter.classList.toggle('is-selected', selected);
        filter.setAttribute('aria-pressed', String(selected));
    });
    document.querySelectorAll('.moderation-event[data-event-category]').forEach((row) => {
        row.hidden = button.dataset.eventCategory !== 'all' && row.dataset.eventCategory !== button.dataset.eventCategory;
    });
}));
document.querySelectorAll('[data-appointment-filter]').forEach((button) => button.addEventListener('click', () => {
    document.querySelectorAll('[data-appointment-filter]').forEach((filter) => {
        const selected = filter === button;
        filter.classList.toggle('is-selected', selected);
        filter.setAttribute('aria-pressed', String(selected));
    });
    document.querySelectorAll('.moderation-appointment').forEach((row) => {
        row.hidden = button.dataset.appointmentFilter !== 'all' && row.dataset.appointmentStatus !== button.dataset.appointmentFilter;
    });
}));
document.querySelectorAll('[data-admin-tab]').forEach((button) => button.addEventListener('click', () => setAdminTab(button.dataset.adminTab)));
document.querySelectorAll('[data-admin-tab-target]').forEach((button) => button.addEventListener('click', () => {
    setView('moderation');
    setAdminTab(button.dataset.adminTabTarget);
}));
document.querySelector('[data-scroll-events]').addEventListener('click', () => document.querySelector('#events-list').scrollIntoView({ behavior: 'smooth', block: 'start' }));
document.querySelectorAll('[data-toast]').forEach((button) => button.addEventListener('click', () => showToast(button.dataset.toast)));
document.querySelectorAll('.event-delete-form').forEach((form) => form.addEventListener('submit', (event) => {
    const title = form.closest('.moderation-event')?.querySelector('strong')?.textContent || 'cet événement';
    if (!window.confirm(`Supprimer définitivement « ${title} » ? Les photos et inscriptions associées seront aussi supprimées.`)) {
        event.preventDefault();
    }
}));

document.querySelector('#today-label').textContent = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }).format(new Date()).toLocaleUpperCase('fr-FR');
document.querySelector('#appointment-date')?.setAttribute('min', new Date().toISOString().slice(0, 10));
const localNow = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
document.querySelector('#event-start')?.setAttribute('min', localNow);
renderEvents();
renderProfile();
renderNews();
if (window.BDE_INITIAL_VIEW && document.getElementById(`view-${window.BDE_INITIAL_VIEW}`)) {
    setView(window.BDE_INITIAL_VIEW);
}