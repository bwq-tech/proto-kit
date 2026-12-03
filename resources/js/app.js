import Alpine from 'alpinejs';
import QRCode from 'qrcode';

const UUID_STORAGE_KEY = 'tp_client_uuid';
const THEME_STORAGE_KEY = 'pk_theme';
const UUID_REGEX = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

function isValidUuid(value) {
    return typeof value === 'string' && UUID_REGEX.test(value.trim());
}

function generateUuid() {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID().toLowerCase();
    }

    if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
        const bytes = new Uint8Array(16);
        crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    }

    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (Math.random() * 16) | 0;
        const v = c === 'x' ? r : (r & 0x3) | 0x8;
        return v.toString(16);
    });
}

function readCookie(name) {
    const match = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));
    return match ? decodeURIComponent(match[1]) : null;
}

function writeCookie(name, value, maxAgeSeconds = 315360000) {
    const secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${name}=${encodeURIComponent(value)}; Path=/; Max-Age=${maxAgeSeconds}; SameSite=Lax${secure}`;
}

async function copyToClipboard(text) {
    if (!text) return false;
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch {
        // Fallback below
    }

    try {
        const el = document.createElement('textarea');
        el.value = text;
        el.setAttribute('readonly', '');
        el.style.position = 'fixed';
        el.style.opacity = '0';
        el.style.left = '-9999px';
        document.body.appendChild(el);
        el.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(el);
        return ok;
    } catch {
        return false;
    }
}

async function renderQrDataUrl(content) {
    if (!content) return '';
    try {
        return await QRCode.toDataURL(content, {
            width: 300,
            margin: 2,
            errorCorrectionLevel: 'M',
            color: { dark: '#09090b', light: '#ffffff' },
        });
    } catch {
        try {
            return await QRCode.toDataURL(content, {
                width: 300,
                margin: 2,
                errorCorrectionLevel: 'L',
                color: { dark: '#09090b', light: '#ffffff' },
            });
        } catch {
            return '';
        }
    }
}

Alpine.data('converterApp', (config) => ({
    clientUuid: '',
    uuidInput: '',
    showUuidEditor: false,
    theme: 'dark',

    title: '',
    rawInput: '',
    submitting: false,
    errorMessage: '',
    invalidLines: [],
    showInvalidDetails: false,

    activeRecord: config.initialRecord || null,
    activeClient: 'clash',
    qrMode: 'scheme', // 'scheme' | 'url'
    qrDataUrl: '',
    detailTab: 'none', // 'none' | 'preview' | 'nodes'
    copiedKey: '',

    // Single-node QR modal
    nodeQrModalOpen: false,
    nodeQrTarget: null,
    nodeQrStyle: 'shadowrocket',
    nodeQrDataUrl: '',

    // Right history drawer
    drawerOpen: false,
    historyLoading: false,
    historySearch: '',
    history: Array.isArray(config.initialHistory) ? config.initialHistory : [],

    // Toast notifications
    toasts: [],

    clientsMeta: config.clientsMeta || {},
    retentionDays: config.retentionDays || 7,
    csrfToken: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',

    async init() {
        this.initTheme();
        this.initClientUuid(config.initialClientUuid);

        if (config.notice) {
            this.notify(config.notice, 'warning');
        }

        if (this.activeRecord) {
            this.title = this.activeRecord.title || '';
            this.rawInput = this.activeRecord.raw_input || '';
            await this.updateQr();
        } else if (config.requestedToken) {
            await this.selectHistoryItem(config.requestedToken, false);
        }

        if (!config.initialClientUuid || config.initialClientUuid !== this.clientUuid) {
            await this.refreshHistory();
        }

        window.addEventListener('popstate', () => {
            const match = window.location.pathname.match(/^\/r\/([a-f0-9]{16,32})$/);
            if (match) {
                this.selectHistoryItem(match[1], false);
            } else if (window.location.pathname === '/') {
                this.activeRecord = null;
                this.qrDataUrl = '';
                this.detailTab = 'none';
            }
        });
    },

    initTheme() {
        const saved = localStorage.getItem(THEME_STORAGE_KEY);
        if (saved === 'dark' || saved === 'light') {
            this.theme = saved;
        } else {
            this.theme = 'dark';
        }
        document.documentElement.setAttribute('data-theme', this.theme);
    },

    toggleTheme() {
        this.theme = this.theme === 'dark' ? 'light' : 'dark';
        localStorage.setItem(THEME_STORAGE_KEY, this.theme);
        document.documentElement.setAttribute('data-theme', this.theme);
    },

    initClientUuid(ssrUuid) {
        let uuid = localStorage.getItem(UUID_STORAGE_KEY);
        if (!isValidUuid(uuid)) {
            const cookieUuid = readCookie(UUID_STORAGE_KEY);
            if (isValidUuid(cookieUuid)) {
                uuid = cookieUuid.trim().toLowerCase();
            } else if (isValidUuid(ssrUuid)) {
                uuid = ssrUuid.trim().toLowerCase();
            } else {
                uuid = generateUuid();
            }
        } else {
            uuid = uuid.trim().toLowerCase();
        }

        this.persistUuid(uuid);
    },

    persistUuid(uuid) {
        this.clientUuid = uuid;
        this.uuidInput = uuid;
        try {
            localStorage.setItem(UUID_STORAGE_KEY, uuid);
        } catch {
            // Cookie fallback
        }
        writeCookie(UUID_STORAGE_KEY, uuid);
    },

    async applyCustomUuid() {
        const candidate = (this.uuidInput || '').trim().toLowerCase();
        if (!isValidUuid(candidate)) {
            this.notify('请输入标准 UUID 格式（如 550e8400-e29b-41d4-a716-446655440000）', 'error');
            return;
        }
        this.persistUuid(candidate);
        this.showUuidEditor = false;
        this.activeRecord = null;
        await this.refreshHistory();
        this.notify('已切换用户 UUID 并同步历史记录', 'success');
    },

    get lineCount() {
        if (!this.rawInput.trim()) return 0;
        return this.rawInput
            .split(/\r?\n/)
            .map((l) => l.trim())
            .filter((l) => l && !l.startsWith('#') && !l.startsWith('//')).length;
    },

    get currentClientData() {
        if (!this.activeRecord || !this.activeRecord.clients) return null;
        return this.activeRecord.clients[this.activeClient] || null;
    },

    get activeQrContent() {
        const client = this.currentClientData;
        if (!client) return '';
        if (this.qrMode === 'scheme' && client.scheme_url) {
            return client.scheme_url;
        }
        return client.sub_url;
    },

    get filteredHistory() {
        const kw = this.historySearch.trim().toLowerCase();
        if (!kw) return this.history;
        return this.history.filter(
            (item) =>
                (item.title || '').toLowerCase().includes(kw) ||
                (item.created_at || '').toLowerCase().includes(kw)
        );
    },

    fillSample() {
        this.title = '多协议混合示例节点组';
        this.rawInput = [
            'ss://YWVzLTI1Ni1nY206ZGVtb19wYXNzMTIz@198.51.100.11:8388#HK-Shadowsocks',
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@198.51.100.22:443?encryption=none&security=tls&sni=demo.pages.dev&fp=chrome&type=ws&host=demo.pages.dev&path=%2F#US-VLESS-WS',
            'vless://98ab7bf6-6645-4dc2-84e0-05c287f5ba19@203.0.113.33:443?encryption=none&security=reality&sni=www.microsoft.com&fp=chrome&pbk=4x1Q6mK8nL9pR2vW5yZ8bC3dF6hJ9kM2nP5qS8tV1wY&sid=6ba85179e30d4fc2&type=tcp&flow=xtls-rprx-vision#JP-VLESS-Reality',
            'hy2://demo:hy2pass123@203.0.113.44:8443?sni=bing.com&insecure=1&fastopen=1#KR-Hysteria2',
            'trojan://tr_secret_pw@192.0.2.55:443?security=tls&sni=cdn.example.com&type=tcp#SG-Trojan',
            'socks5://alice:s3cr3t@192.0.2.66:1080#US-住宅SOCKS5',
        ].join('\n');
        this.errorMessage = '';
        this.invalidLines = [];
    },

    clearForm() {
        this.title = '';
        this.rawInput = '';
        this.errorMessage = '';
        this.invalidLines = [];
    },

    startNewConversion() {
        this.activeRecord = null;
        this.title = '';
        this.rawInput = '';
        this.errorMessage = '';
        this.invalidLines = [];
        this.qrDataUrl = '';
        this.detailTab = 'none';
        window.history.pushState({}, '', '/');
    },

    toggleDetailTab(tab) {
        this.detailTab = this.detailTab === tab ? 'none' : tab;
    },

    async submitConversion() {
        if (!this.rawInput.trim()) {
            this.errorMessage = '请先粘贴至少一条代理节点（SS / VLESS / VMess / Trojan / Hysteria2 / TUIC / SOCKS5 / HTTP 或 Base64 订阅）。';
            return;
        }

        this.submitting = true;
        this.errorMessage = '';
        this.invalidLines = [];

        try {
            const response = await fetch(config.routes.convert, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': this.csrfToken,
                    'X-Client-UUID': this.clientUuid,
                },
                body: JSON.stringify({
                    client_uuid: this.clientUuid,
                    title: this.title,
                    raw_input: this.rawInput,
                }),
            });

            const data = await response.json();

            if (!response.ok) {
                this.errorMessage = data.message || '解析失败，请检查输入格式。';
                this.invalidLines = data.invalid_lines || [];
                this.notify(this.errorMessage, 'error');
                return;
            }

            this.activeRecord = data.record;
            this.history = data.history || this.history;
            this.invalidLines = data.record?.invalid_lines || [];
            this.title = data.record?.title || this.title;
            this.activeClient = 'clash';
            this.qrMode = 'scheme';
            this.detailTab = 'none';

            if (data.record?.page_url) {
                window.history.pushState({}, '', data.record.page_url);
            }

            await this.updateQr();
            this.notify(data.message || '转换成功', 'success');

            this.$nextTick(() => {
                document.getElementById('result-section')?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start',
                });
            });
        } catch {
            this.errorMessage = '网络请求异常，请稍后重试。';
            this.notify(this.errorMessage, 'error');
        } finally {
            this.submitting = false;
        }
    },

    async refreshHistory() {
        if (!this.clientUuid) return;
        this.historyLoading = true;
        try {
            const res = await fetch(config.routes.history, {
                headers: {
                    Accept: 'application/json',
                    'X-Client-UUID': this.clientUuid,
                },
            });
            if (res.ok) {
                const data = await res.json();
                this.history = data.history || [];
            }
        } catch {
            // Silent background error
        } finally {
            this.historyLoading = false;
        }
    },

    async openDrawer() {
        this.drawerOpen = true;
        await this.refreshHistory();
    },

    async selectHistoryItem(token, pushUrl = true) {
        try {
            const res = await fetch(`${config.routes.recordBase}/${token}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Client-UUID': this.clientUuid,
                },
            });

            const data = await res.json();

            if (!res.ok) {
                this.notify(data.message || '该记录不存在或已超过 7 天过期失效', 'warning');
                await this.refreshHistory();
                return;
            }

            this.activeRecord = data.record;
            this.title = data.record.title || '';
            this.rawInput = data.record.raw_input || '';
            this.invalidLines = data.record.invalid_lines || [];
            this.errorMessage = '';
            this.qrMode = this.currentClientData?.scheme_url ? 'scheme' : 'url';

            if (pushUrl && data.record.page_url) {
                window.history.pushState({}, '', data.record.page_url);
            }

            await this.updateQr();
            this.drawerOpen = false;
            this.notify(`已加载：${data.record.title}`, 'info');
        } catch {
            this.notify('加载历史记录失败，请重试', 'error');
        }
    },

    async deleteRecord(token) {
        if (!window.confirm('确定软删除该记录？删除后对应的所有 HTTP 订阅链接将立即失效。')) {
            return;
        }

        try {
            const res = await fetch(`${config.routes.recordBase}/${token}`, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': this.csrfToken,
                    'X-Client-UUID': this.clientUuid,
                },
            });

            const data = await res.json();

            if (!res.ok) {
                this.notify(data.message || '删除失败', 'error');
                return;
            }

            this.history = data.history || this.history.filter((i) => i.token !== token);

            if (this.activeRecord && this.activeRecord.token === token) {
                this.activeRecord = null;
                this.qrDataUrl = '';
                this.detailTab = 'none';
                window.history.pushState({}, '', '/');
            }

            this.notify(data.message || '已软删除', 'success');
        } catch {
            this.notify('删除失败，请检查网络连接', 'error');
        }
    },

    async switchClient(clientKey) {
        this.activeClient = clientKey;
        const client = this.currentClientData;
        if (client && !client.scheme_url) {
            this.qrMode = 'url';
        }
        await this.updateQr();
    },

    async switchQrMode(mode) {
        this.qrMode = mode;
        await this.updateQr();
    },

    async updateQr() {
        const content = this.activeQrContent;
        this.qrDataUrl = await renderQrDataUrl(content);
    },

    downloadQrImage() {
        if (!this.qrDataUrl || !this.activeRecord) return;
        const link = document.createElement('a');
        link.href = this.qrDataUrl;
        link.download = `protokit-${this.activeRecord.token}-${this.activeClient}-${this.qrMode}.png`;
        link.click();
    },

    async openNodeQr(node) {
        this.nodeQrTarget = node;
        this.nodeQrStyle = node?.has_distinct_shadowrocket ? 'shadowrocket' : 'standard';
        this.nodeQrModalOpen = true;
        await this.updateNodeQr();
    },

    async switchNodeQrStyle(style) {
        this.nodeQrStyle = style;
        await this.updateNodeQr();
    },

    async updateNodeQr() {
        if (!this.nodeQrTarget) return;
        const uri =
            this.nodeQrStyle === 'shadowrocket'
                ? this.nodeQrTarget.uri_shadowrocket
                : this.nodeQrTarget.uri_standard;
        this.nodeQrDataUrl = await renderQrDataUrl(uri);
    },

    async copyClientConfig(key = 'preview_copy') {
        const client = this.currentClientData;
        if (!client) return;

        const label = `${client.short} 完整配置`;

        if (!client.preview_truncated) {
            await this.copyText(client.preview, label, key);
            return;
        }

        if (client._fullConfig) {
            await this.copyText(client._fullConfig, label, key);
            return;
        }

        const fullUrl = `${client.sub_url}${client.sub_url.includes('?') ? '&' : '?'}copy=1`;

        try {
            if (typeof ClipboardItem !== 'undefined' && navigator.clipboard?.write && window.isSecureContext) {
                const textPromise = fetch(fullUrl)
                    .then((res) => {
                        if (!res.ok) throw new Error('fetch failed');
                        return res.text();
                    })
                    .then((text) => {
                        client._fullConfig = text;
                        return new Blob([text], { type: 'text/plain' });
                    });

                await navigator.clipboard.write([new ClipboardItem({ 'text/plain': textPromise })]);
                this.markCopied(key, label);
                return;
            }
        } catch {
            // Fall back to direct fetch + copyToClipboard below
        }

        try {
            const res = await fetch(fullUrl);
            if (!res.ok) throw new Error('fetch failed');
            const fullText = await res.text();
            client._fullConfig = fullText;
            await this.copyText(fullText, label, key);
        } catch {
            await this.copyText(client.preview, `${client.short} 预览配置`, key);
        }
    },

    markCopied(key, label) {
        if (key) {
            this.copiedKey = key;
            setTimeout(() => {
                if (this.copiedKey === key) this.copiedKey = '';
            }, 1800);
        }
        this.notify(`已复制${label}`, 'success');
    },

    async copyText(text, label = '内容', key = '') {
        const ok = await copyToClipboard(text);
        if (ok) {
            this.markCopied(key, label);
        } else {
            this.notify('复制失败，请手动选中复制', 'error');
        }
    },

    notify(message, type = 'info') {
        const id = Date.now() + Math.random();
        this.toasts.push({ id, message, type });
        setTimeout(() => {
            this.toasts = this.toasts.filter((t) => t.id !== id);
        }, 3200);
    },
}));

window.Alpine = Alpine;
Alpine.start();
