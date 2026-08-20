// URL relativa — funciona em subpastas (/ssp_inventory_update/public/)
const API = '/inventario/api';

const App = {
    currentPage: 'dashboard',
    normalizeData: null,
    normalizeActiveTab: 'onsign-matched',
    normalizeFilters: { network: '', search: '' },
    normalizeSearchTimer: null,
    checkingData: null,
    checkingFilterTimer: null,
    loadingDepth: 0,
    loadingMessage: 'Processando...',
    loadingKind: 'default',

    async init() {
        this.lastUpload = null;
        this.bindNavigation();
        this.bindUpload();
        this.bindSearch();
        this.bindRules();
        this.bindExport();
        this.bindNormalize();
        AuthUI.bindGateEvents();
        const authenticated = await AuthUI.bootstrap();
        this.bindChecking();
        this.bindUsers();
        this.bindSecurity();
        if (!authenticated) return;
        this.onAuthenticated();
    },

    onAuthenticated() {
        this.syncAutofillUsername();
        this.loadDashboard();
    },

    syncAutofillUsername() {
        const username = AuthUI.user?.username || '';
        document.querySelectorAll('.form-autofill-username').forEach(input => {
            input.value = username;
        });
    },

    get isLoading() {
        return this.loadingDepth > 0;
    },

    showLoading(message = 'Processando...', kind = 'default') {
        this.loadingDepth++;
        this.loadingMessage = message;
        this.loadingKind = kind;
        this.updateLoadingOverlay();
    },

    setLoadingMessage(message, kind = null) {
        this.loadingMessage = message;
        if (kind !== null) {
            this.loadingKind = kind;
        }
        this.updateLoadingOverlay();
    },

    hideLoading() {
        this.loadingDepth = Math.max(0, this.loadingDepth - 1);
        this.updateLoadingOverlay();
    },

    updateLoadingOverlay() {
        const overlay = document.getElementById('loading-overlay');
        const messageEl = document.getElementById('loading-message');
        const active = this.loadingDepth > 0;

        document.body.classList.toggle('loading-active', active);
        overlay.classList.toggle('active', active);
        overlay.dataset.kind = this.loadingKind;
        messageEl.textContent = this.loadingMessage;
        overlay.setAttribute('aria-busy', active ? 'true' : 'false');
    },

    async withLoading(message, fn, kind = 'default') {
        this.showLoading(message, kind);
        try {
            return await fn();
        } finally {
            this.hideLoading();
        }
    },

    loadingMessageFor(endpoint, method = 'GET') {
        const path = endpoint.split('?')[0];
        const m = method.toUpperCase();

        if (path === '/auth/me' || path === '/auth/csrf') {
            return { message: 'Verificando sessão...', kind: 'read' };
        }
        if (path.startsWith('/auth/')) {
            return { message: 'Processando autenticação...', kind: 'write' };
        }
        if (path.startsWith('/users')) {
            return { message: 'Gerenciando usuários...', kind: 'write' };
        }
        if (path === '/upload' && m === 'POST') {
            return { message: 'Processando planilha Excel...', kind: 'process' };
        }
        if (path === '/import/approve') {
            return { message: 'Gravando dados no banco de dados...', kind: 'write' };
        }
        if (path === '/import/reject') {
            return { message: 'Registrando rejeição...', kind: 'write' };
        }
        if (path.startsWith('/import/batches/')) {
            return { message: 'Lendo detalhes da importação...', kind: 'read' };
        }
        if (path === '/import/batches') {
            return { message: 'Carregando alterações pendentes...', kind: 'read' };
        }
        if (path === '/dashboard') {
            return { message: 'Carregando dashboard...', kind: 'read' };
        }
        if (path === '/normalize') {
            return { message: 'Lendo dados de normalização...', kind: 'read' };
        }
        if (path === '/match/auto') {
            return { message: 'Executando cruzamento automático...', kind: 'process' };
        }
        if (path === '/match/learn' || path === '/match/manual' || path === '/match/create-code'
            || path === '/match/relink' || path === '/match/unlink') {
            return { message: 'Salvando vínculo...', kind: 'write' };
        }
        if (path === '/match/planning-search') {
            return { message: 'Buscando códigos Planning...', kind: 'read' };
        }
        if (path.startsWith('/checking/address-lookup/')) {
            return { message: 'Buscando endereços...', kind: 'read' };
        }
        if (path === '/match/suggest') {
            return { message: 'Gerando sugestão de código...', kind: 'read' };
        }
        if (path === '/search') {
            return { message: 'Pesquisando na base de dados...', kind: 'read' };
        }
        if (path === '/search/networks') {
            return { message: 'Carregando redes...', kind: 'read' };
        }
        if (path === '/export' && m === 'POST') {
            return { message: 'Gerando arquivo de exportação...', kind: 'process' };
        }
        if (path.startsWith('/screens/') && !path.includes('unified')) {
            return { message: 'Carregando detalhes...', kind: 'read' };
        }
        if (path === '/export/history') {
            return { message: 'Carregando histórico...', kind: 'read' };
        }
        if (path === '/checking/screen') {
            return { message: 'Revalidando player corrigido...', kind: 'process' };
        }
        if (path === '/checking') {
            return { message: 'Executando verificações de cadastro...', kind: 'process' };
        }
        if (path === '/checking/apply') {
            return { message: 'Aplicando correção...', kind: 'write' };
        }
        if (path === '/checking/networks') {
            return { message: 'Carregando redes...', kind: 'read' };
        }
        if (path === '/rules') {
            return m === 'GET'
                ? { message: 'Carregando regras...', kind: 'read' }
                : { message: 'Salvando regra...', kind: 'write' };
        }
        if (path === '/rules/test') {
            return { message: 'Testando fórmula...', kind: 'process' };
        }
        if (path.startsWith('/rules/') && m === 'DELETE') {
            return { message: 'Removendo regra...', kind: 'write' };
        }

        return { message: 'Processando...', kind: 'default' };
    },

    apiUrl(endpoint) {
        return API + endpoint;
    },

    async fetch(endpoint, options = {}, meta = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const auto = this.loadingMessageFor(endpoint, method);
        const message = meta.message ?? auto.message;
        const kind = meta.kind ?? auto.kind;
        const skipLoading = meta.skipLoading === true;
        const skipAuthRedirect = meta.skipAuthRedirect === true;

        const run = async () => {
            try {
                const headers = {
                    Accept: 'application/json',
                    ...(options.headers || {}),
                };
                const method = (options.method || 'GET').toUpperCase();
                if (method !== 'GET' && method !== 'HEAD') {
                    if (!headers['Content-Type'] && !(options.body instanceof FormData)) {
                        headers['Content-Type'] = 'application/json';
                    }
                    if (AuthUI.csrfToken) {
                        headers['X-CSRF-Token'] = AuthUI.csrfToken;
                    }
                }

                const fetchOptions = {
                    ...options,
                    headers,
                    credentials: 'same-origin',
                };
                if (meta.timeoutMs && !fetchOptions.signal) {
                    fetchOptions.signal = AbortSignal.timeout(meta.timeoutMs);
                }

                const res = await fetch(this.apiUrl(endpoint), fetchOptions);
                const contentType = res.headers.get('content-type') || '';
                const text = await res.text();

                if (!contentType.includes('application/json')) {
                    const snippet = text.replace(/\s+/g, ' ').slice(0, 200);
                    throw new Error(`Resposta inválida da API (${res.status}). URL: ${this.apiUrl(endpoint)} — ${snippet}`);
                }

                const data = JSON.parse(text);
                if (data.csrf_token) {
                    AuthUI.csrfToken = data.csrf_token;
                }
                if (res.status === 401) {
                    if (!skipAuthRedirect) {
                        AuthUI.user = null;
                        await AuthUI.showGate('login');
                    }
                    throw new Error(data.error || 'Não autenticado');
                }
                if (data.error && data.success === false) {
                    throw new Error(data.error);
                }
                if (!res.ok) {
                    if (res.status === 524 || res.status === 504) {
                        throw new Error(
                            'Tempo esgotado no servidor. Filtre por base/rede ou execute novamente — o checking roda em lotes menores.'
                        );
                    }
                    throw new Error(data.error || `Erro ${res.status}`);
                }
                return data;
            } catch (err) {
                if (err?.name === 'TimeoutError' || err?.name === 'AbortError') {
                    const timeoutErr = new Error(
                        'Tempo esgotado aguardando o servidor. Tente filtrar por base/rede ou reduzir o escopo.'
                    );
                    if (!skipAuthRedirect) {
                        this.toast(timeoutErr.message, 'error');
                        timeoutErr._toastShown = true;
                    }
                    throw timeoutErr;
                }
                if (!err._toastShown && !skipAuthRedirect) {
                    this.toast(err.message, 'error');
                    err._toastShown = true;
                }
                throw err;
            }
        };

        if (skipLoading) {
            return run();
        }

        return this.withLoading(message, run, kind);
    },

    toast(message, type = 'info') {
        const container = document.getElementById('toast-container');
        const el = document.createElement('div');
        el.className = `toast toast-${type}`;
        el.textContent = message;
        container.appendChild(el);
        setTimeout(() => el.remove(), 4000);
    },

    bindNavigation() {
        document.querySelectorAll('.nav-item').forEach(item => {
            item.addEventListener('click', (e) => {
                e.preventDefault();
                if (this.isLoading) return;
                const page = item.dataset.page;
                this.navigate(page);
            });
        });
    },

    navigate(page) {
        if (this.isLoading) return;
        this.currentPage = page;
        document.querySelectorAll('.nav-item').forEach(n => n.classList.toggle('active', n.dataset.page === page));
        document.querySelectorAll('.page').forEach(p => p.classList.toggle('active', p.id === `page-${page}`));

        const loaders = {
            dashboard: () => this.loadDashboard(),
            changes: () => this.loadChanges(),
            normalize: () => this.loadNormalize(),
            search: () => this.loadSearchNetworks(),
            checking: () => this.loadCheckingNetworks(),
            rules: () => this.loadRules(),
            export: () => this.loadExportHistory(),
            users: () => this.loadUsers(),
            security: () => this.loadSecurity(),
        };
        loaders[page]?.();
    },

    async loadDashboard() {
        try {
            const data = await this.fetch('/dashboard');
            if (data.success === false) {
                this.showDashboardDbError(data.error, data.hint);
                return;
            }

            document.getElementById('stat-planning').textContent = (data.planning ?? 0).toLocaleString();
            document.getElementById('stat-onsign').textContent = data.onsign.toLocaleString();
            document.getElementById('stat-invian').textContent = data.invian.toLocaleString();
            document.getElementById('stat-links').textContent = data.links.toLocaleString();

            const badge = document.getElementById('pending-badge');
            if (data.pending_imports > 0) {
                badge.textContent = data.pending_imports;
                badge.style.display = '';
            } else {
                badge.style.display = 'none';
            }

            const logsEl = document.getElementById('recent-logs');
            if (!data.recent_logs?.length) {
                logsEl.innerHTML = '<div class="empty-state">Nenhuma atividade recente</div>';
                return;
            }
            logsEl.innerHTML = data.recent_logs.map(log => `
                <div class="log-item">
                    <span><span class="action">${log.action}</span> · ${log.entity_type || ''} ${log.user_name}</span>
                    <span class="time">${this.formatDate(log.created_at)}</span>
                </div>
            `).join('');
        } catch (err) {
            this.showDashboardDbError(err.message);
        }
    },

    showDashboardDbError(message, hint = '') {
        ['stat-planning', 'stat-onsign', 'stat-invian', 'stat-links'].forEach(id => {
            document.getElementById(id).textContent = '—';
        });
        document.getElementById('pending-badge').style.display = 'none';
        document.getElementById('recent-logs').innerHTML =
            `<div class="empty-state db-error">${this.escapeHtml(message || 'Erro ao conectar ao banco')}<br><small>${this.escapeHtml(hint || 'Verifique se o MySQL está rodando e execute: php database/test-connection.php')}</small></div>`;
        this.toast('MySQL indisponível. Verifique se o serviço está em execução.', 'error');
    },

    bindUpload() {
        const zone = document.getElementById('upload-zone');
        const input = document.getElementById('file-input');

        zone.addEventListener('click', () => {
            if (this.isLoading) return;
            input.click();
        });
        zone.addEventListener('dragover', (e) => {
            if (this.isLoading) return;
            e.preventDefault();
            zone.classList.add('dragover');
        });
        zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));
        zone.addEventListener('drop', (e) => {
            e.preventDefault();
            zone.classList.remove('dragover');
            if (this.isLoading) return;
            if (e.dataTransfer.files.length) this.uploadFile(e.dataTransfer.files[0]);
        });
        input.addEventListener('change', () => {
            if (this.isLoading) return;
            if (input.files.length) this.uploadFile(input.files[0]);
        });
    },

    async uploadFile(file) {
        if (this.isLoading) return;

        const formData = new FormData();
        formData.append('file', file);

        const resultEl = document.getElementById('upload-result');
        resultEl.style.display = 'block';
        resultEl.innerHTML = '';

        try {
            const data = await this.fetch('/upload', { method: 'POST', body: formData });
            this.lastUpload = data;
            const changes = data.changes || {};
            const mapping = data.mapping_stats || {};
            const mappingWarning = mapping.skipped > 0
                ? `<p style="color:var(--warning);margin-top:8px"><strong>Atenção:</strong> ${mapping.skipped} linha(s) sem identificador mapeado (${mapping.mapped}/${mapping.total} OK). A aprovação pode falhar.</p>`
                : '';
            const networkScope = data.network_scope
                ? `<p style="color:var(--info);margin-top:8px"><strong>Escopo:</strong> ${data.network_scope}</p>`
                : '';
            resultEl.innerHTML = `
                <h4>✅ Arquivo processado</h4>
                <p><strong>Base identificada:</strong> <span class="tag tag-${data.source}">${data.source.toUpperCase()}</span>
                ${data.network ? ` · Rede: <strong>${data.network}</strong>` : ''}</p>
                ${networkScope}
                <p><strong>Total de registros:</strong> ${data.total_rows}</p>
                <p><strong>Identificadores mapeados:</strong> ${mapping.mapped ?? data.total_rows}/${mapping.total ?? data.total_rows}</p>
                ${mappingWarning}
                <p><strong>Alterações detectadas:</strong>
                    ${changes.new ? `<span class="tag tag-new">${changes.new} novos</span> ` : ''}
                    ${changes.modified ? `<span class="tag tag-modified">${changes.modified} modificados</span> ` : ''}
                    ${changes.removed ? `<span class="tag tag-removed">${changes.removed} removidos</span> ` : ''}
                    ${changes.unchanged ? `${changes.unchanged} inalterados` : ''}
                </p>
                <div style="margin-top:16px" class="action-group">
                    ${this.actionIcon('check', 'Aprovar alterações', `App.approveBatch(${data.batch_id})`, 'success')}
                    ${this.actionIcon('close', 'Rejeitar', `App.rejectBatch(${data.batch_id})`, 'danger')}
                    ${this.actionIcon('list', 'Ver detalhes', `App.showChangeDetails(${data.batch_id})`)}
                </div>
            `;
            this.toast('Arquivo importado com sucesso!', 'success');
        } catch (err) {
            resultEl.innerHTML = `<p style="color:var(--danger)">Erro: ${err.message}</p>`;
        }
    },

    async approveBatch(batchId) {
        if (this.isLoading) return;

        try {
            const result = await this.fetch('/import/approve', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ batch_id: batchId }),
            });
            const applied = result.applied || {};
            const saved = applied.saved ?? ((applied.new || 0) + (applied.modified || 0));
            this.toast(`${saved} registro(s) gravado(s) no banco de dados.`, 'success');
            document.getElementById('upload-result').style.display = 'none';
            this.lastUpload = null;
            await this.loadDashboard();
            if (this.currentPage === 'changes') {
                await this.loadChanges();
            }
        } catch (err) {
            // toast já exibido pelo fetch
        }
    },

    async showChangeDetails(batchId) {
        if (this.isLoading) return;

        let detail;
        if (this.lastUpload && this.lastUpload.batch_id === batchId && this.lastUpload.summary) {
            detail = {
                batch: {
                    id: batchId,
                    source_system: this.lastUpload.source,
                    filename: 'Importação atual',
                    network: this.lastUpload.network,
                    total_rows: this.lastUpload.total_rows,
                },
                summary: this.lastUpload.summary,
            };
        } else {
            detail = await this.fetch(`/import/batches/${batchId}`);
        }

        const batch = detail.batch;
        const summary = detail.summary || [];

        this.showModal(
            `Resumo das Alterações — ${batch.source_system?.toUpperCase() || ''}`,
            `
                <p style="margin-bottom:12px;color:var(--text-secondary)">
                    <strong>${batch.filename || 'Arquivo'}</strong>
                    ${batch.network ? ` · Rede: ${batch.network}` : ''}
                    · ${batch.total_rows || 0} registros na planilha
                </p>
                ${this.renderChangeSummary(summary)}
            `,
            [
                { label: 'Fechar', class: 'btn-secondary', action: () => this.closeModal() },
                { label: 'Aprovar', class: 'btn-success', action: async () => {
                    this.closeModal();
                    await this.approveBatch(batchId);
                }},
            ]
        );
    },

    renderChangeSummary(summary) {
        if (!summary.length) {
            return '<div class="empty-state">Nenhuma alteração pendente</div>';
        }

        return summary.slice(0, 50).map(item => {
            let body = '';
            if (item.type === 'new') {
                body = `<p style="color:var(--success);margin-top:6px">${item.description || 'Nova tela'}</p>`;
            } else if (item.type === 'removed') {
                body = `<p style="color:var(--danger);margin-top:6px">${item.description || 'Tela removida'}</p>`;
            } else if (item.changes?.length) {
                body = `<ul style="margin:8px 0 0 18px;font-size:13px;color:var(--text-secondary)">
                    ${item.changes.map(c => `<li><strong>${c.field}:</strong> "${c.old || '—'}" → "${c.new || '—'}"</li>`).join('')}
                </ul>`;
            } else {
                body = `<p style="margin-top:6px;color:var(--text-secondary)">${item.description || 'Dados atualizados'}</p>`;
            }

            return `
                <div style="padding:12px 0;border-bottom:1px solid var(--border)">
                    <div style="display:flex;align-items:center;gap:8px">
                        <span class="tag tag-${item.type}">${item.type}</span>
                        <strong>${item.label || item.key}</strong>
                    </div>
                    <small style="color:var(--text-muted)">ID: ${item.key}</small>
                    ${body}
                </div>
            `;
        }).join('') + (summary.length > 50 ? `<p style="margin-top:12px;color:var(--text-muted)">... e mais ${summary.length - 50} registros</p>` : '');
    },

    async rejectBatch(batchId) {
        if (this.isLoading) return;

        await this.fetch('/import/reject', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ batch_id: batchId }),
        });
        this.toast('Importação rejeitada.', 'info');
        document.getElementById('upload-result').style.display = 'none';
        this.lastUpload = null;
        if (this.currentPage === 'changes') {
            await this.loadChanges();
        }
    },

    async loadChanges() {
        return this.withLoading('Carregando alterações pendentes...', async () => {
            const data = await this.fetch('/import/batches?status=pending', {}, { skipLoading: true });
            const container = document.getElementById('changes-list');

            if (!data.batches?.length) {
                container.innerHTML = '<div class="card empty-state">Nenhuma alteração pendente</div>';
                return;
            }

            container.innerHTML = '';
            for (const batch of data.batches) {
                const detail = await this.fetch(`/import/batches/${batch.id}`, {}, { skipLoading: true });
                const summary = detail.summary || [];
                const counts = { new: 0, modified: 0, removed: 0 };
                summary.forEach(s => { if (counts[s.type] !== undefined) counts[s.type]++; });

                const card = document.createElement('div');
                card.className = 'change-card';
                card.innerHTML = `
                <div class="change-card-header">
                    <div>
                        <span class="tag tag-${batch.source_system}">${batch.source_system.toUpperCase()}</span>
                        <strong>${batch.filename}</strong>
                        ${batch.network ? ` · ${batch.network}` : ''}
                        <br><small style="color:var(--text-muted)">${this.formatDate(batch.uploaded_at)} · ${batch.total_rows} registros</small>
                    </div>
                    <div class="change-card-actions action-group">
                        ${this.actionIcon('list', 'Ver detalhes', `App.showChangeDetails(${batch.id})`)}
                        ${this.actionIcon('check', 'Aprovar', `App.approveBatch(${batch.id})`, 'success')}
                        ${this.actionIcon('close', 'Rejeitar', `App.rejectBatch(${batch.id})`, 'danger')}
                    </div>
                </div>
                <p>
                    ${counts.new ? `<span class="tag tag-new">${counts.new} novos</span> ` : ''}
                    ${counts.modified ? `<span class="tag tag-modified">${counts.modified} modificados</span> ` : ''}
                    ${counts.removed ? `<span class="tag tag-removed">${counts.removed} removidos</span> ` : ''}
                </p>
                ${this.renderChangeSummary(summary.slice(0, 5))}
                ${summary.length > 5 ? `<div style="margin-top:8px">${this.actionIcon('list', `Ver todos (${summary.length})`, `App.showChangeDetails(${batch.id})`)}</div>` : ''}
            `;
                container.appendChild(card);
            }
        }, 'read');
    },

    bindNormalize() {
        document.getElementById('btn-auto-match').addEventListener('click', async () => {
            if (this.isLoading) return;
            const data = await this.fetch('/match/auto', { method: 'POST' });
            const total = (data.onsign?.matched || 0) + (data.invian?.matched || 0);
            this.toast(`Auto-match concluído: ${total} vínculos criados`, 'success');
            this.loadNormalize();
        });

        document.querySelectorAll('#page-normalize .tab').forEach(tab => {
            tab.addEventListener('click', () => {
                if (this.isLoading) return;
                document.querySelectorAll('#page-normalize .tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                this.normalizeActiveTab = tab.dataset.tab;
                this.updateNormalizeNetworkOptions();
                this.renderNormalizeTab(this.normalizeActiveTab);
            });
        });

        document.getElementById('normalize-search').addEventListener('input', (e) => {
            clearTimeout(this.normalizeSearchTimer);
            this.normalizeSearchTimer = setTimeout(() => {
                this.normalizeFilters.search = e.target.value.trim();
                this.renderNormalizeTab(this.normalizeActiveTab);
            }, 300);
        });

        document.getElementById('normalize-network').addEventListener('change', (e) => {
            this.normalizeFilters.network = e.target.value;
            this.renderNormalizeTab(this.normalizeActiveTab);
        });
    },

    getNormalizeSource(tab) {
        return tab.startsWith('onsign') ? 'onsign' : 'invian';
    },

    getNormalizeNetworks(source) {
        const matched = this.normalizeData?.[`${source}_matched`] || [];
        const unmatched = this.normalizeData?.[`${source}_unmatched`] || [];
        const networks = new Set();
        [...matched, ...unmatched].forEach(r => {
            if (r.network) networks.add(r.network);
        });
        return [...networks].sort((a, b) => a.localeCompare(b, 'pt-BR'));
    },

    updateNormalizeNetworkOptions() {
        const select = document.getElementById('normalize-network');
        if (!select || !this.normalizeData) return;

        const source = this.getNormalizeSource(this.normalizeActiveTab);
        const networks = this.getNormalizeNetworks(source);
        const current = this.normalizeFilters.network;

        if (current && !networks.includes(current)) {
            this.normalizeFilters.network = '';
        }

        select.innerHTML = '<option value="">Todas as redes</option>' +
            networks.map(n => `<option value="${this.escapeHtml(n)}"${n === this.normalizeFilters.network ? ' selected' : ''}>${this.escapeHtml(n)}</option>`).join('');
    },

    normalizeSearchableText(record) {
        return [
            record.player_name,
            record.player_id,
            record.unit_code,
            record.face,
            record.venue_name,
            record.location,
            record.city,
            record.network,
            record.planning_code,
            record.planning_name,
            record.planning_city,
        ].filter(Boolean).join(' ').toLowerCase();
    },

    filterNormalizeRecords(records) {
        let filtered = records || [];
        const { network, search } = this.normalizeFilters;

        if (network) {
            filtered = filtered.filter(r => (r.network || '') === network);
        }

        if (search) {
            const q = search.toLowerCase();
            filtered = filtered.filter(r => this.normalizeSearchableText(r).includes(q));
        }

        return filtered;
    },

    updateNormalizeResultCount(shown, total) {
        const el = document.getElementById('normalize-result-count');
        if (!el) return;

        const hasFilter = this.normalizeFilters.network || this.normalizeFilters.search;
        el.classList.toggle('is-filtered', hasFilter && shown !== total);

        if (hasFilter) {
            el.textContent = `Mostrando ${shown} de ${total}`;
        } else {
            el.textContent = `${total} registro${total === 1 ? '' : 's'}`;
        }
    },

    escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    },

    escapeJsString(value) {
        return String(value).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
    },

    icon(name) {
        const icons = {
            view: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>',
            edit: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>',
            link: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
            learn: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>',
            create: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/></svg>',
            delete: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>',
            check: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>',
            skip: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>',
            close: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
            list: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>',
            download: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
        };
        return icons[name] || '';
    },

    actionIcon(name, title, onclick, variant = 'secondary') {
        return `<button type="button" class="btn btn-sm btn-icon btn-${variant}" title="${this.escapeHtml(title)}" aria-label="${this.escapeHtml(title)}" onclick="${onclick}">${this.icon(name)}</button>`;
    },

    actionGroup(buttons) {
        return `<div class="action-group">${buttons.filter(Boolean).join('')}</div>`;
    },

    screenFieldLabels: {
        planning: {
            planning_code: 'Código Planning',
            display_name: 'Nome',
            network: 'Rede',
            venue: 'Local',
            city: 'Cidade',
            state: 'Estado',
            address: 'Endereço',
            screen_type: 'Tipo de tela',
            format: 'Formato',
            slots_per_loop: 'Slots por loop',
            loop_seconds: 'Loop (segundos)',
            spots_per_hour: 'Spots por hora',
            resolution_width: 'Largura (px)',
            resolution_height: 'Altura (px)',
            panel_width_ft: 'Painel largura (ft)',
            panel_height_ft: 'Painel altura (ft)',
            latitude: 'Latitude',
            longitude: 'Longitude',
            cpm: 'CPM',
            monthly_rate: 'Valor mensal',
            postal_code: 'CEP',
            neighborhood: 'Bairro',
            country: 'País',
            street: 'Logradouro',
            street_number: 'Número',
            complement: 'Complemento',
            width_cm: 'Largura (cm)',
            height_cm: 'Altura (cm)',
            created_at: 'Criado em',
            updated_at: 'Atualizado em',
        },
        onsign: {
            player_name: 'Player',
            player_id: 'Player ID',
            legacy_player_id: 'Legacy Player ID',
            network: 'Rede',
            venue_name: 'Local',
            location: 'Localização',
            city: 'Cidade',
            state: 'Estado',
            latitude: 'Latitude',
            longitude: 'Longitude',
            screen_brand: 'Marca',
            screen_model: 'Modelo',
            resolution: 'Resolução',
            adsmovil_uuid: 'Adsmovil UUID',
            hivestack_api_key: 'Hivestack API Key',
            outcon_publisher_id: 'Outcon Publisher ID',
            outcon_screen_id: 'Outcon Screen ID',
            postal_code: 'CEP',
            neighborhood: 'Bairro',
            country: 'País',
            street: 'Logradouro',
            street_number: 'Número',
            complement: 'Complemento',
            width_cm: 'Largura (cm)',
            height_cm: 'Altura (cm)',
            resolution_width: 'Largura resolução (px)',
            resolution_height: 'Altura resolução (px)',
            created_at: 'Criado em',
            updated_at: 'Atualizado em',
        },
        invian: {
            player_id: 'Player ID',
            unit_code: 'Unidade',
            face: 'Face',
            network: 'Rede',
            city: 'Cidade',
            screen_type: 'Tipo de tela',
            address: 'Endereço',
            postal_code: 'CEP',
            neighborhood: 'Bairro',
            state: 'Estado',
            country: 'País',
            street: 'Logradouro',
            street_number: 'Número',
            complement: 'Complemento',
            schedule: 'Horário',
            latitude: 'Latitude',
            longitude: 'Longitude',
            width_cm: 'Largura (cm)',
            height_cm: 'Altura (cm)',
            enabled: 'Ativo',
            created_at: 'Criado em',
            updated_at: 'Atualizado em',
        },
    },

    formatDetailValue(value, key = null) {
        if (value === null || value === undefined) return null;
        if (key === 'enabled' || key === 'is_active') return Number(value) === 1 ? 'Sim' : 'Não';
        if (typeof value === 'boolean') return value ? 'Sim' : 'Não';
        if (typeof value === 'object') return JSON.stringify(value, null, 2);
        return String(value);
    },

    humanizeFieldName(key) {
        return String(key)
            .replace(/_/g, ' ')
            .replace(/\b\w/g, char => char.toUpperCase());
    },

    stripLinkMeta(record) {
        const copy = { ...record };
        ['link_id', 'link_type', 'confidence', 'notes'].forEach(key => delete copy[key]);
        return copy;
    },

    renderAllFields(source, record) {
        if (!record) return '';

        const labels = this.screenFieldLabels[source] || {};
        const skip = new Set(['raw_data']);
        const linkFields = new Set(['link_id', 'link_type', 'confidence', 'notes']);
        const keys = Object.keys(record).filter(key => !skip.has(key) && !linkFields.has(key));

        keys.sort((a, b) => {
            const aKnown = labels[a] ? 0 : 1;
            const bKnown = labels[b] ? 0 : 1;
            if (aKnown !== bKnown) return aKnown - bKnown;
            return a.localeCompare(b, 'pt-BR');
        });

        return keys.map(key => {
            const raw = record[key];
            const formatted = this.formatDetailValue(raw, key);
            const display = formatted === null || formatted === ''
                ? '—'
                : this.escapeHtml(formatted);
            const label = labels[key] || this.humanizeFieldName(key);
            return `<div class="detail-item"><span class="detail-label">${this.escapeHtml(label)}</span><span class="detail-value">${display}</span></div>`;
        }).join('');
    },

    renderRawDataSection(rawData) {
        if (!rawData || (typeof rawData === 'object' && !Object.keys(rawData).length)) {
            return '';
        }

        const content = typeof rawData === 'string'
            ? rawData
            : JSON.stringify(rawData, null, 2);

        return `
            <details class="detail-section">
                <summary style="cursor:pointer;font-weight:600;color:var(--text-secondary)">Dados brutos da planilha</summary>
                <pre class="detail-raw">${this.escapeHtml(content)}</pre>
            </details>
        `;
    },

    renderLinkMeta(meta, source, sourceId) {
        if (!meta?.link_id) return '';

        return `
            <div class="detail-link-meta">
                <span class="tag tag-${this.escapeHtml(meta.link_type || 'manual')}">${this.escapeHtml(meta.link_type || 'manual')}</span>
                <span>Confiança: ${meta.confidence ?? 0}%</span>
                ${meta.notes ? `<span>Obs: ${this.escapeHtml(meta.notes)}</span>` : ''}
                ${this.actionIcon('edit', 'Editar vínculo', `App.showEditLinkModal('${source}', ${meta.link_id}, ${sourceId})`)}
            </div>
        `;
    },

    renderInlineLinkForm(source, sourceId) {
        return `
            <div class="detail-link-form">
                <p class="form-hint">Este player ainda não possui vínculo com o Planning. Informe o código para vincular.</p>
                <label for="detail-link-planning-code">Código Planning</label>
                <input type="text" id="detail-link-planning-code" placeholder="Digite ou busque um código Planning" autocomplete="off">
                <div id="detail-link-planning-results" class="planning-search-results"></div>
                <div class="action-group">
                    ${this.actionIcon('link', 'Vincular ao Planning', `App.linkFromDetailModal('${source}', ${sourceId})`, 'primary')}
                </div>
            </div>
        `;
    },

    renderDetailPanel(panelId, title, source, record, options = {}) {
        const {
            open = true,
            linkMeta = null,
            customBody = null,
            sourceId = null,
            linkSource = null,
        } = options;

        const body = customBody || `
            ${linkMeta ? this.renderLinkMeta(linkMeta, linkSource || source, sourceId) : ''}
            <div class="detail-grid">${this.renderAllFields(source, record)}</div>
            ${this.renderRawDataSection(record?.raw_data)}
        `;

        return `
            <section class="detail-panel" data-panel="${panelId}">
                <button type="button" class="detail-panel-header" onclick="App.toggleDetailPanel('${panelId}')" aria-expanded="${open ? 'true' : 'false'}">
                    <span class="tag tag-${source}">${this.escapeHtml(title)}</span>
                    <span class="detail-panel-toggle">${open ? 'Ocultar' : 'Mostrar'}</span>
                </button>
                <div class="detail-panel-body" ${open ? '' : 'hidden'}>${body}</div>
            </section>
        `;
    },

    toggleDetailPanel(panelId) {
        const panel = document.querySelector(`[data-panel="${panelId}"]`);
        if (!panel) return;

        const body = panel.querySelector('.detail-panel-body');
        const header = panel.querySelector('.detail-panel-header');
        const toggle = panel.querySelector('.detail-panel-toggle');
        const isHidden = body.hasAttribute('hidden');

        if (isHidden) {
            body.removeAttribute('hidden');
            header.setAttribute('aria-expanded', 'true');
            toggle.textContent = 'Ocultar';
        } else {
            body.setAttribute('hidden', '');
            header.setAttribute('aria-expanded', 'false');
            toggle.textContent = 'Mostrar';
        }
    },

    bindPlanningSearchInput(inputId, resultsId) {
        const input = document.getElementById(inputId);
        const resultsEl = document.getElementById(resultsId);
        if (!input || !resultsEl) return;

        let searchTimer = null;
        input.addEventListener('input', () => {
            clearTimeout(searchTimer);
            const q = input.value.trim();
            if (q.length < 2) {
                resultsEl.innerHTML = '';
                return;
            }
            searchTimer = setTimeout(async () => {
                const data = await this.fetch(
                    `/match/planning-search?q=${encodeURIComponent(q)}`,
                    {},
                    { skipLoading: true }
                );
                const results = data.results || [];
                if (!results.length) {
                    resultsEl.innerHTML = '<div class="planning-search-empty">Nenhum código encontrado</div>';
                    return;
                }
                resultsEl.innerHTML = results.map(p => `
                    <button type="button" class="planning-search-item" data-code="${this.escapeHtml(p.planning_code)}">
                        <strong>${this.escapeHtml(p.planning_code)}</strong>
                        <span>${this.escapeHtml(p.display_name || p.network || '')}${p.city ? ` · ${this.escapeHtml(p.city)}` : ''}</span>
                    </button>
                `).join('');
                resultsEl.querySelectorAll('.planning-search-item').forEach(btn => {
                    btn.addEventListener('click', () => {
                        input.value = btn.dataset.code;
                        resultsEl.innerHTML = '';
                    });
                });
            }, 300);
        });
    },

    getAddressLookupContext(scopeEl) {
        const card = scopeEl?.closest?.('.checking-issue') || scopeEl;
        if (!card) {
            return { city: '', state: '' };
        }

        const readField = (field) => {
            const autocomplete = card.querySelector(`[data-autocomplete="${field}"]`);
            if (autocomplete?.value?.trim()) {
                return autocomplete.value.trim();
            }
            const regular = card.querySelector(`[data-field="${field}"].checking-address-edit`);
            return regular?.value?.trim() || '';
        };

        return {
            city: readField('city'),
            state: readField('state'),
        };
    },

    renderAddressAutocompleteInput({
        field,
        inputId,
        value,
        inputClass = 'checking-address-edit',
        dataField,
        context = {},
    }) {
        if (!['city', 'neighborhood'].includes(field)) {
            return `<input type="text" id="${inputId}" class="${inputClass}" data-field="${this.escapeHtml(dataField)}" value="${this.escapeHtml(String(value))}">`;
        }

        const attrs = [
            'type="text"',
            `id="${inputId}"`,
            `class="${inputClass} address-autocomplete-input"`,
            `data-field="${this.escapeHtml(dataField)}"`,
            `data-autocomplete="${field}"`,
            'autocomplete="off"',
            `value="${this.escapeHtml(String(value))}"`,
        ];
        if (context.state) {
            attrs.push(`data-lookup-state="${this.escapeHtml(context.state)}"`);
        }
        if (field === 'neighborhood' && context.city) {
            attrs.push(`data-lookup-city="${this.escapeHtml(context.city)}"`);
        }

        return `
            <div class="address-autocomplete">
                <input ${attrs.join(' ')}>
                <div class="address-autocomplete-results" hidden></div>
            </div>
        `;
    },

    bindAddressAutocomplete(root = document.getElementById('checking-results')) {
        if (!root) return;

        root.querySelectorAll('.address-autocomplete-input').forEach(input => {
            if (input.dataset.autocompleteBound === '1') {
                return;
            }
            input.dataset.autocompleteBound = '1';

            const wrapper = input.closest('.address-autocomplete');
            const resultsEl = wrapper?.querySelector('.address-autocomplete-results');
            if (!resultsEl) return;

            let searchTimer = null;
            let activeIndex = -1;

            const closeResults = () => {
                resultsEl.innerHTML = '';
                resultsEl.hidden = true;
                activeIndex = -1;
            };

            const pickItem = (button) => {
                input.value = button.dataset.value || '';
                closeResults();
                input.dispatchEvent(new Event('input', { bubbles: true }));
            };

            input.addEventListener('input', () => {
                clearTimeout(searchTimer);
                const query = input.value.trim();
                if (query.length < 2) {
                    closeResults();
                    return;
                }

                searchTimer = setTimeout(async () => {
                    const type = input.dataset.autocomplete;
                    const card = input.closest('.checking-issue');
                    const context = this.getAddressLookupContext(card);
                    const params = new URLSearchParams({ q: query });
                    if (context.state) params.set('state', context.state);
                    if (type === 'neighborhood' && context.city) {
                        params.set('city', context.city);
                    }

                    const endpoint = type === 'city'
                        ? `/checking/address-lookup/cities?${params.toString()}`
                        : `/checking/address-lookup/neighborhoods?${params.toString()}`;

                    const data = await this.fetch(endpoint, {}, { skipLoading: true });
                    const results = data.results || [];
                    if (!results.length) {
                        resultsEl.innerHTML = '<div class="address-autocomplete-empty">Nenhum resultado encontrado</div>';
                        resultsEl.hidden = false;
                        return;
                    }

                    resultsEl.innerHTML = results.map((item, index) => {
                        const subtitle = type === 'city'
                            ? (item.state || '')
                            : [item.city, item.state].filter(Boolean).join(' · ');
                        return `
                            <button
                                type="button"
                                class="address-autocomplete-item"
                                data-value="${this.escapeHtml(item.value)}"
                                data-index="${index}"
                            >
                                <strong>${this.escapeHtml(item.value)}</strong>
                                ${subtitle ? `<span>${this.escapeHtml(subtitle)}</span>` : ''}
                            </button>
                        `;
                    }).join('');
                    resultsEl.hidden = false;

                    resultsEl.querySelectorAll('.address-autocomplete-item').forEach(button => {
                        button.addEventListener('mousedown', (event) => {
                            event.preventDefault();
                            pickItem(button);
                        });
                    });
                }, 250);
            });

            input.addEventListener('blur', () => {
                setTimeout(closeResults, 150);
            });

            input.addEventListener('keydown', (event) => {
                const items = [...resultsEl.querySelectorAll('.address-autocomplete-item')];
                if (!items.length) return;

                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    activeIndex = Math.min(activeIndex + 1, items.length - 1);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    activeIndex = Math.max(activeIndex - 1, 0);
                } else if (event.key === 'Enter' && activeIndex >= 0) {
                    event.preventDefault();
                    pickItem(items[activeIndex]);
                    return;
                } else if (event.key === 'Escape') {
                    closeResults();
                    return;
                } else {
                    return;
                }

                items.forEach((item, index) => {
                    item.classList.toggle('is-active', index === activeIndex);
                });
            });
        });
    },

    buildScreenDetailBody(data, source, id) {
        const record = data.record || {};
        const links = data.links || {};
        const planningLinks = links.planning || [];
        const panels = [];

        if (source === 'planning') {
            panels.push(this.renderDetailPanel('detail-planning', 'Planning', 'planning', record, { open: true }));

            (links.onsign || []).forEach((onsignRecord, index) => {
                panels.push(this.renderDetailPanel(
                    `detail-onsign-${index}`,
                    `OnSign${links.onsign.length > 1 ? ` #${index + 1}` : ''} — ${onsignRecord.player_name || onsignRecord.player_id}`,
                    'onsign',
                    onsignRecord,
                    { open: index === 0 }
                ));
            });

            (links.invian || []).forEach((invianRecord, index) => {
                panels.push(this.renderDetailPanel(
                    `detail-invian-${index}`,
                    `Invian${links.invian.length > 1 ? ` #${index + 1}` : ''} — ${invianRecord.unit_code || invianRecord.player_id}`,
                    'invian',
                    invianRecord,
                    { open: index === 0 }
                ));
            });
        } else {
            const sourceTitle = source === 'onsign'
                ? `OnSign — ${record.player_name || record.player_id || id}`
                : `Invian — ${record.unit_code || record.player_id || id}`;

            panels.push(this.renderDetailPanel(`detail-${source}`, sourceTitle, source, record, { open: true }));

            if (planningLinks.length) {
                planningLinks.forEach((planningRecord, index) => {
                    const cleanRecord = this.stripLinkMeta(planningRecord);
                    const linkMeta = {
                        link_id: planningRecord.link_id,
                        link_type: planningRecord.link_type,
                        confidence: planningRecord.confidence,
                        notes: planningRecord.notes,
                    };
                    panels.push(this.renderDetailPanel(
                        `detail-planning-${index}`,
                        `Planning${planningLinks.length > 1 ? ` #${index + 1}` : ''} — ${cleanRecord.planning_code || cleanRecord.display_name || 'Vinculado'}`,
                        'planning',
                        cleanRecord,
                        {
                            open: true,
                            linkMeta,
                            sourceId: id,
                            linkSource: source,
                        }
                    ));
                });
            } else {
                panels.push(this.renderDetailPanel(
                    'detail-planning-link',
                    'Planning — Vincular',
                    'planning',
                    null,
                    {
                        open: true,
                        customBody: this.renderInlineLinkForm(source, id),
                    }
                ));
            }
        }

        return `<div class="detail-panels">${this.renderCheckingSuppressionBanner(source, id, data.checking_suppressions || [])}${panels.join('')}</div>`;
    },

    renderCheckingSuppressionBanner(source, screenId, suppressions = []) {
        const geo = suppressions.find(item => item.check_type === 'geo_mismatch');
        const address = suppressions.find(item => item.check_type === 'address_components');
        if (!geo && !address) return '';

        const banners = [];

        if (geo) {
            const ignoredAt = geo.ignored_at
                ? new Date(geo.ignored_at.replace(' ', 'T')).toLocaleString('pt-BR')
                : '';
            banners.push(`
                <div class="checking-suppression-banner">
                    <div>
                        <strong>Divergência coordenadas x endereço ignorada</strong>
                        <p class="form-hint">Esta unidade não será sinalizada novamente por divergência de coordenadas enquanto o endereço permanecer igual.${ignoredAt ? ` Registrado em ${this.escapeHtml(ignoredAt)}.` : ''}</p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-secondary btn-sm"
                        onclick="App.revalidateCheckingSuppression('${this.escapeJsString(source)}', ${Number(screenId)}, 'geo_mismatch')"
                    >Revalidar coordenadas</button>
                </div>
            `);
        }

        if (address) {
            const ignoredAt = address.ignored_at
                ? new Date(address.ignored_at.replace(' ', 'T')).toLocaleString('pt-BR')
                : '';
            banners.push(`
                <div class="checking-suppression-banner">
                    <div>
                        <strong>Sugestão automática de endereço ignorada</strong>
                        <p class="form-hint">Esta unidade não receberá novamente a mesma sugestão de correção enquanto o cadastro e a geolocalização permanecerem iguais.${ignoredAt ? ` Registrado em ${this.escapeHtml(ignoredAt)}.` : ''}</p>
                    </div>
                    <button
                        type="button"
                        class="btn btn-secondary btn-sm"
                        onclick="App.revalidateCheckingSuppression('${this.escapeJsString(source)}', ${Number(screenId)}, 'address_components')"
                    >Revalidar sugestão</button>
                </div>
            `);
        }

        return banners.join('');
    },

    async revalidateCheckingSuppression(source, screenId, checkType) {
        if (this.isLoading) return;

        const isGeo = checkType === 'geo_mismatch';
        const confirmed = await this.confirmModal({
            title: isGeo ? 'Revalidar coordenadas' : 'Revalidar sugestão de endereço',
            body: isGeo
                ? '<p>Deseja reativar a verificação de divergência entre endereço e coordenadas para esta unidade?</p>'
                : '<p>Deseja reativar as sugestões automáticas de correção de endereço para esta unidade?</p>',
            confirmLabel: 'Revalidar',
            confirmClass: 'btn-primary',
        });
        if (!confirmed) return;

        await this.withLoading(isGeo ? 'Revalidando coordenadas...' : 'Revalidando sugestão...', async () => {
            await this.fetch('/checking/unignore', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    source,
                    screen_id: screenId,
                    check_type: checkType,
                }),
            }, { skipLoading: true });

            const recheck = await this.fetch(
                `/checking/screen?source=${encodeURIComponent(source)}&screen_id=${screenId}&types=${encodeURIComponent(checkType)}&force=1&geocode_limit=10`,
                {},
                { skipLoading: true }
            );

            const issues = recheck.issues || [];
            if (this.checkingData?.issues) {
                this.removeCheckingIssuesForPlayer(source, screenId);
                this.addCheckingIssues(issues);
                this.renderCheckingResults(this.checkingData);
            }

            if (issues.length) {
                this.toast(isGeo
                    ? 'Divergência de coordenadas reativada para esta unidade.'
                    : 'Sugestão de endereço reativada para esta unidade.', 'success');
            } else {
                this.toast('Revalidação concluída. Nenhuma inconsistência encontrada.', 'success');
            }

            const modalOpen = document.getElementById('modal-overlay')?.classList.contains('active');
            if (modalOpen) {
                await this.showScreenDetail(source, screenId);
            }
        }, 'write');
    },

    async revalidateGeoMismatch(source, screenId) {
        return this.revalidateCheckingSuppression(source, screenId, 'geo_mismatch');
    },

    async linkFromDetailModal(source, sourceId) {
        if (this.isLoading) return;

        const planningCode = document.getElementById('detail-link-planning-code')?.value.trim();
        if (!planningCode) {
            this.toast('Informe o código Planning.', 'error');
            return;
        }

        await this.fetch('/match/manual', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ source, source_id: sourceId, planning_code: planningCode }),
        });

        this.toast('Vínculo criado!', 'success');
        if (this.currentPage === 'normalize') {
            await this.loadNormalize();
        }
        await this.showScreenDetail(source, sourceId);
    },

    async showScreenDetail(source, id) {
        if (this.isLoading) return;

        const data = await this.fetch(`/screens/${source}/${id}`);
        const record = data.record || {};
        const title = record.player_name || record.planning_code || record.unit_code || record.player_id || `#${id}`;
        const body = this.buildScreenDetailBody(data, source, id);

        this.showModal(`Detalhes — ${title}`, body, [
            { label: 'Fechar', class: 'btn-secondary', action: () => this.closeModal() },
        ], { wide: true });

        this.bindPlanningSearchInput('detail-link-planning-code', 'detail-link-planning-results');
    },

    async loadNormalize() {
        this.normalizeData = await this.fetch('/normalize');
        const stats = this.normalizeData.stats;

        document.getElementById('normalize-stats').innerHTML = `
            <div class="norm-stat"><div class="value">${stats.onsign_linked}/${stats.onsign_total}</div><div class="label">OnSign Vinculados</div></div>
            <div class="norm-stat"><div class="value">${stats.onsign_unlinked}</div><div class="label">OnSign Sem Vínculo</div></div>
            <div class="norm-stat"><div class="value">${stats.invian_linked}/${stats.invian_total}</div><div class="label">Invian Vinculados</div></div>
            <div class="norm-stat"><div class="value">${stats.invian_unlinked}</div><div class="label">Invian Sem Vínculo</div></div>
        `;

        document.querySelectorAll('#page-normalize .tab').forEach(t => {
            t.classList.toggle('active', t.dataset.tab === this.normalizeActiveTab);
        });

        const searchInput = document.getElementById('normalize-search');
        if (searchInput && searchInput.value !== this.normalizeFilters.search) {
            searchInput.value = this.normalizeFilters.search;
        }

        this.updateNormalizeNetworkOptions();
        this.renderNormalizeTab(this.normalizeActiveTab);
    },

    renderNormalizeTab(tab) {
        const container = document.getElementById('normalize-content');
        if (!this.normalizeData) return;

        const dataMap = {
            'onsign-matched': { data: this.normalizeData.onsign_matched, type: 'matched', source: 'onsign' },
            'onsign-unmatched': { data: this.normalizeData.onsign_unmatched, type: 'unmatched', source: 'onsign' },
            'invian-matched': { data: this.normalizeData.invian_matched, type: 'matched', source: 'invian' },
            'invian-unmatched': { data: this.normalizeData.invian_unmatched, type: 'unmatched', source: 'invian' },
        };

        const { data, type, source } = dataMap[tab];
        const total = data?.length || 0;
        const filtered = this.filterNormalizeRecords(data);
        this.updateNormalizeResultCount(filtered.length, total);

        if (!total) {
            container.innerHTML = '<div class="empty-state">Nenhum registro encontrado</div>';
            return;
        }

        if (!filtered.length) {
            container.innerHTML = '<div class="empty-state">Nenhum registro corresponde aos filtros aplicados</div>';
            return;
        }

        if (type === 'matched') {
            container.innerHTML = `<table class="data-table">
                <thead><tr>
                    <th>${source === 'onsign' ? 'Player' : 'Unidade'}</th>
                    <th>Rede</th>
                    <th>Planning Code</th>
                    <th>Confiança</th>
                    <th>Tipo</th>
                    <th>Ações</th>
                </tr></thead>
                <tbody>${filtered.map(r => `<tr>
                    <td>${this.escapeHtml(r.player_name || r.unit_code || '-')}</td>
                    <td>${this.escapeHtml(r.network || '-')}</td>
                    <td><strong>${this.escapeHtml(r.planning_code)}</strong></td>
                    <td>${r.confidence}%</td>
                    <td><span class="tag tag-${r.link_type}">${r.link_type}</span></td>
                    <td class="action-cell">${this.actionGroup([
                        this.actionIcon('view', 'Visualizar player', `App.showScreenDetail('${source}', ${r.source_id})`),
                        this.actionIcon('edit', 'Editar vínculo', `App.showEditLinkModal('${source}', ${r.link_id}, ${r.source_id})`),
                    ])}</td>
                </tr>`).join('')}</tbody>
            </table>`;
        } else {
            container.innerHTML = `<table class="data-table">
                <thead><tr>
                    <th>${source === 'onsign' ? 'Player' : 'Player ID'}</th>
                    <th>${source === 'onsign' ? 'Local' : 'Unidade'}</th>
                    <th>Rede</th>
                    <th>Ações</th>
                </tr></thead>
                <tbody>${filtered.map(r => `<tr>
                    <td>${this.escapeHtml(r.player_name || r.player_id)}</td>
                    <td>${this.escapeHtml(r.venue_name || r.unit_code || '-')}</td>
                    <td>${this.escapeHtml(r.network || '-')}</td>
                    <td class="action-cell">${this.actionGroup([
                        this.actionIcon('view', 'Visualizar player', `App.showScreenDetail('${source}', ${r.id})`),
                        this.actionIcon('link', 'Vincular', `App.showManualLinkModal('${source}', ${r.id})`, 'primary'),
                        this.actionIcon('learn', 'Aprender mapeamento', `App.showLearnModal('${source}', ${r.id}, '${(r.player_name || r.unit_code || '').replace(/'/g, "\\'")}')`),
                        this.actionIcon('create', 'Criar código Planning', `App.showCreateCodeModal('${source}', ${r.id})`),
                    ])}</td>
                </tr>`).join('')}</tbody>
            </table>`;
        }
    },

    showEditLinkModal(source, linkId, sourceId) {
        const records = this.normalizeData?.[`${source}_matched`] || [];
        const record = records.find(r => r.link_id === linkId);
        const label = record?.player_name || record?.unit_code || `#${sourceId}`;
        const currentCode = record?.planning_code || '';
        this.showLinkModal({ source, linkId, sourceId, label, currentCode, mode: 'edit' });
    },

    showManualLinkModal(source, sourceId) {
        const tabKey = `${source}_unmatched`;
        const records = this.normalizeData?.[tabKey] || [];
        const record = records.find(r => r.id === sourceId);
        const label = record?.player_name || record?.unit_code || record?.player_id || `#${sourceId}`;
        this.showLinkModal({ source, linkId: null, sourceId, label, currentCode: '', mode: 'create' });
    },

    showLinkModal({ source, linkId, sourceId, label, currentCode, mode }) {
        const isEdit = mode === 'edit';
        const title = isEdit ? 'Editar Vínculo Planning' : 'Vincular a Planning';

        this.showModal(title, `
            <p>${isEdit ? 'Corrigir vínculo de' : 'Vincular'} <strong>${label}</strong>${isEdit ? ` (atual: <code>${currentCode}</code>)` : ''}:</p>
            <p class="form-hint">Mesmo vínculos com 100% de confiança podem ser corrigidos — útil quando uma unidade possui várias telas com códigos Planning distintos.</p>
            <div class="form-group" style="margin-top:16px">
                <label>Código Planning</label>
                <input type="text" id="link-planning-code" value="${isEdit ? '' : ''}" placeholder="Digite ou busque um código Planning" autocomplete="off">
                <div id="link-planning-results" class="planning-search-results"></div>
            </div>
            <div class="form-group">
                <label>Observações (opcional)</label>
                <textarea id="link-notes" rows="2" placeholder="Motivo da correção manual"></textarea>
            </div>
        `, [
            { label: 'Cancelar', class: 'btn-secondary', action: () => this.closeModal() },
            ...(isEdit ? [{ label: 'Remover vínculo', class: 'btn-danger', action: async () => {
                if (!confirm('Remover este vínculo? A tela voltará para a lista de sem vínculo.')) return;
                await this.fetch('/match/unlink', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ link_id: linkId, source }),
                });
                this.toast('Vínculo removido.', 'success');
                this.closeModal();
                this.loadNormalize();
            }}] : []),
            { label: isEdit ? 'Salvar correção' : 'Vincular', class: 'btn-primary', action: async () => {
                const planningCode = document.getElementById('link-planning-code').value.trim();
                const notes = document.getElementById('link-notes').value.trim() || null;
                if (!planningCode) {
                    this.toast('Informe o código Planning.', 'error');
                    return;
                }

                const endpoint = isEdit ? '/match/relink' : '/match/manual';
                const body = isEdit
                    ? { link_id: linkId, source, planning_code: planningCode, notes }
                    : { source, source_id: sourceId, planning_code: planningCode, notes };

                await this.fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(body),
                });

                this.toast(isEdit ? 'Vínculo atualizado!' : 'Vínculo criado!', 'success');
                this.closeModal();
                this.loadNormalize();
            }},
        ]);

        this.bindPlanningSearchInput('link-planning-code', 'link-planning-results');

        const input = document.getElementById('link-planning-code');
        if (isEdit && currentCode) {
            input.placeholder = `Substituir ${currentCode}`;
        }
        input.focus();
    },

    showLearnModal(source, sourceId, name) {
        this.showModal('Aprender Mapeamento', `
            <p>Vincular <strong>${name}</strong> a um código Planning:</p>
            <div class="form-group" style="margin-top:16px">
                <label>Código Planning</label>
                <input type="text" id="learn-planning-code" placeholder="Ex: 2262-AND-T02">
            </div>
            <div class="form-group">
                <label>Campo de Origem</label>
                <select id="learn-source-field">
                    <option value="player_name">Nome do Player / Player Name</option>
                    <option value="unit_code">Unidade</option>
                </select>
            </div>
        `, [
            { label: 'Cancelar', class: 'btn-secondary', action: () => this.closeModal() },
            { label: 'Salvar Aprendizado', class: 'btn-primary', action: async () => {
                await this.fetch('/match/learn', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        source,
                        source_field: document.getElementById('learn-source-field').value,
                        source_pattern: name,
                        planning_code: document.getElementById('learn-planning-code').value,
                    }),
                });
                this.toast('Mapeamento aprendido!', 'success');
                this.closeModal();
                this.loadNormalize();
            }},
        ]);
    },

    async showCreateCodeModal(source, sourceId) {
        const data = await this.fetch('/match/suggest', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ source, source_id: sourceId }),
        });

        this.showModal('Criar Código Planning', `
            <p>A tela não existe no Planning. Crie um novo código:</p>
            <div class="form-group" style="margin-top:16px">
                <label>Código Planning</label>
                <input type="text" id="create-planning-code" value="${data.suggested_code || ''}" placeholder="Ex: 2262-AND-T15">
            </div>
            <small style="color:var(--text-muted)">Sugestão baseada no padrão existente no inventário</small>
        `, [
            { label: 'Cancelar', class: 'btn-secondary', action: () => this.closeModal() },
            { label: 'Criar e Vincular', class: 'btn-primary', action: async () => {
                const code = document.getElementById('create-planning-code').value;
                const created = await App.fetch('/match/create-code', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ code, data: {} }),
                });
                if (created.planning_id) {
                    await App.fetch('/match/manual', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ source, source_id: sourceId, planning_id: created.planning_id }),
                    });
                }
                App.toast(`Código ${code} criado e vinculado!`, 'success');
                App.closeModal();
                App.loadNormalize();
            }},
        ]);
    },

    checkingTypeLabels: {
        address_components: 'CEP / Bairro / Cidade / Estado / País',
        address_street: 'Logradouro e número',
        address_incomplete: 'Endereço incompleto',
        missing_address: 'Sem endereço',
        geo_mismatch: 'Coordenadas x endereço',
        invalid_resolution: 'Resolução inválida',
        resolution_parse: 'Normalizar resolução',
        invalid_dimensions: 'Dimensões inválidas',
        dimension_conversion: 'Converter dimensões',
    },

    bindChecking() {
        if (document.body.dataset.checkingBound) return;
        document.body.dataset.checkingBound = '1';
        this.renderCheckingFilterTypeOptions();
        document.getElementById('btn-run-checking').addEventListener('click', () => this.runChecking());
        document.getElementById('checking-source').addEventListener('change', () => this.loadCheckingNetworks());
        document.getElementById('checking-display-filters')?.addEventListener('change', (e) => {
            if (e.target.matches('.checking-filter-input')) {
                this.applyCheckingDisplayFilters();
            }
        });
        document.getElementById('checking-filter-keyword')?.addEventListener('input', () => {
            clearTimeout(this.checkingFilterTimer);
            this.checkingFilterTimer = setTimeout(() => this.applyCheckingDisplayFilters(), 200);
        });
        document.getElementById('checking-filter-clear')?.addEventListener('click', () => {
            this.resetCheckingDisplayFilters(true);
        });
        document.getElementById('checking-results').addEventListener('click', (e) => {
            const mapBtn = e.target.closest('.checking-geo-map-btn');
            if (mapBtn) {
                const issueId = mapBtn.dataset.issueId;
                const issue = this.checkingData?.issues?.find(item => item.id === issueId);
                if (issue) this.openGeoMapPicker(issueId, issue);
                return;
            }

            const btn = e.target.closest('[data-checking-apply]');
            if (btn && !this.isLoading) {
                const issueId = btn.dataset.issueId;
                if (issueId) this.applyCheckingFix(issueId);
                return;
            }

            const ignoreBtn = e.target.closest('[data-checking-ignore]');
            if (ignoreBtn && !this.isLoading) {
                const issueId = ignoreBtn.dataset.issueId;
                if (issueId) this.ignoreCheckingFix(issueId);
            }
        });
        document.getElementById('checking-results').addEventListener('change', (e) => {
            if (e.target.matches('.checking-geo-mode-input')) {
                this.toggleGeoMismatchMode(e.target);
            }
            if (e.target.matches('.checking-street-choice-input')) {
                this.syncStreetChoiceManualInput(e.target.closest('.checking-street-choice'));
            }
        });
        document.getElementById('checking-results').addEventListener('input', (e) => {
            if (e.target.matches('.checking-street-choice-manual')) {
                const container = e.target.closest('.checking-street-choice');
                const manualRadio = container?.querySelector('.checking-street-choice-input[data-source="manual"]');
                if (manualRadio && !manualRadio.checked) {
                    manualRadio.checked = true;
                }
                this.syncStreetChoiceManualInput(container);
            }
        });
        document.getElementById('checking-results').addEventListener('focusin', (e) => {
            if (e.target.matches('.checking-street-choice-manual')) {
                const container = e.target.closest('.checking-street-choice');
                const manualRadio = container?.querySelector('.checking-street-choice-input[data-source="manual"]');
                if (manualRadio && !manualRadio.checked) {
                    manualRadio.checked = true;
                    this.syncStreetChoiceManualInput(container);
                }
            }
        });
    },

    syncStreetChoiceManualInput(container) {
        if (!container) return;

        const manualInput = container.querySelector('.checking-street-choice-manual');
        const manualRadio = container.querySelector('.checking-street-choice-input[data-source="manual"]');
        if (!manualInput || !manualRadio) return;

        const isManual = manualRadio.checked;
        manualInput.disabled = !isManual;
        manualInput.classList.toggle('is-active', isManual);
    },

    async loadCheckingNetworks() {
        if (!AuthUI.user) return;

        const source = document.getElementById('checking-source').value;
        const select = document.getElementById('checking-network');
        let current = select.value;

        const querySource = source === 'all' ? '' : source;
        const data = await this.fetch(
            `/checking/networks?source=${encodeURIComponent(querySource)}`,
            {},
            { skipLoading: true }
        );
        const networks = data.networks || [];

        if (current && !networks.includes(current)) {
            current = '';
        }

        select.innerHTML = '<option value="">Todas as redes</option>' +
            networks.map(n => `<option value="${this.escapeHtml(n)}"${n === current ? ' selected' : ''}>${this.escapeHtml(n)}</option>`).join('');
    },

    async runChecking() {
        if (this.isLoading) return;

        const source = document.getElementById('checking-source').value;
        const network = document.getElementById('checking-network').value;
        const type = document.getElementById('checking-type').value;
        const batchLimit = 50;
        const geocodeLimit = 15;
        const sources = source === 'all' ? ['planning', 'onsign', 'invian'] : [source];

        const data = await this.withLoading(
            sources.length > 1 ? 'Executando checking (várias bases)...' : 'Executando checking...',
            async () => {
                const merged = {
                    issues: [],
                    summary: {
                        address_components: 0,
                        address_street: 0,
                        geo_mismatch: 0,
                        invalid_resolution: 0,
                        invalid_dimensions: 0,
                        dimension_conversion: 0,
                    },
                    total_issues: 0,
                    geocode_requests: 0,
                };

                const perSourceGeocode = sources.length > 1
                    ? Math.max(1, Math.ceil(geocodeLimit / sources.length))
                    : geocodeLimit;

                for (let i = 0; i < sources.length; i++) {
                    if (sources.length > 1) {
                        this.setLoadingMessage(
                            `Checking base ${i + 1}/${sources.length} (${sources[i]})...`,
                            'checking'
                        );
                    }

                    const params = new URLSearchParams({
                        source: sources[i],
                        limit: String(batchLimit),
                        geocode_limit: String(perSourceGeocode),
                    });
                    if (network) params.set('network', network);
                    if (type) params.set('types', type);

                    const batch = await this.fetch(`/checking?${params.toString()}`, {}, {
                        skipLoading: true,
                        timeoutMs: 120000,
                    });
                    merged.issues.push(...(batch.issues || []));
                    for (const [key, value] of Object.entries(batch.summary || {})) {
                        if (Object.prototype.hasOwnProperty.call(merged.summary, key)) {
                            merged.summary[key] += Number(value) || 0;
                        }
                    }
                    merged.geocode_requests += batch.geocode_requests || 0;
                }

                merged.total_issues = merged.issues.length;
                return merged;
            },
            'checking'
        );

        this.checkingData = data;
        this.resetCheckingDisplayFilters(false);
        this.renderCheckingResults(data);
    },

    renderCheckingFilterTypeOptions() {
        const container = document.getElementById('checking-filter-types');
        if (!container) return;

        container.innerHTML = Object.entries(this.checkingTypeLabels).map(([value, label]) => `
            <label class="checking-filter-option">
                <input type="checkbox" class="checking-filter-input" name="checking-filter-type" value="${this.escapeHtml(value)}">
                ${this.escapeHtml(label)}
            </label>
        `).join('');
    },

    getCheckedFilterValues(name) {
        return Array.from(document.querySelectorAll(`input[name="${name}"]:checked`))
            .map(input => input.value);
    },

    getCheckingDisplayFilters() {
        return {
            keyword: document.getElementById('checking-filter-keyword')?.value.trim().toLowerCase() || '',
            sources: this.getCheckedFilterValues('checking-filter-source'),
            types: this.getCheckedFilterValues('checking-filter-type'),
        };
    },

    hasActiveCheckingDisplayFilters(filters = null) {
        const active = filters || this.getCheckingDisplayFilters();
        return !!(active.keyword || active.sources.length || active.types.length);
    },

    checkingSearchableText(issue) {
        const parts = [
            issue.screen_label,
            issue.network,
            issue.title,
            issue.message,
            issue.legacy_address,
        ];

        for (const blob of [issue.current, issue.suggested]) {
            if (!blob) continue;
            Object.entries(blob).forEach(([key, value]) => {
                if (key === '_labels' || value == null || value === '') return;
                parts.push(String(value));
            });
        }

        return parts.filter(Boolean).join(' ').toLowerCase();
    },

    filterCheckingIssues(issues = []) {
        const { keyword, sources, types } = this.getCheckingDisplayFilters();

        return issues.filter(issue => {
            if (sources.length && !sources.includes(issue.source)) {
                return false;
            }
            if (types.length && !types.includes(issue.check_type)) {
                return false;
            }
            if (keyword && !this.checkingSearchableText(issue).includes(keyword)) {
                return false;
            }
            return true;
        });
    },

    updateCheckingResultCount(shown, total) {
        const el = document.getElementById('checking-result-count');
        if (!el) return;

        const hasFilter = this.hasActiveCheckingDisplayFilters();
        el.classList.toggle('is-filtered', hasFilter && shown !== total);

        if (!total) {
            el.textContent = '';
            return;
        }

        if (hasFilter) {
            el.textContent = `Mostrando ${shown} de ${total}`;
        } else {
            el.textContent = `${total} apontamento${total === 1 ? '' : 's'}`;
        }
    },

    toggleCheckingDisplayFilters(show) {
        document.getElementById('checking-display-filters')?.classList.toggle('hidden', !show);
    },

    resetCheckingDisplayFilters(rerender = true) {
        const keywordInput = document.getElementById('checking-filter-keyword');
        if (keywordInput) keywordInput.value = '';

        document.querySelectorAll('.checking-filter-input').forEach(input => {
            input.checked = false;
        });

        if (rerender && this.checkingData) {
            this.renderCheckingResults(this.checkingData);
        }
    },

    applyCheckingDisplayFilters() {
        if (this.checkingData) {
            this.renderCheckingIssueList();
        }
    },

    renderCheckingResults(data) {
        this.renderCheckingStats(data);
        this.toggleCheckingDisplayFilters(this.checkingData !== null);
        this.renderCheckingIssueList();
    },

    renderCheckingStats(data) {
        const statsEl = document.getElementById('checking-stats');
        const summary = data.summary || {};
        const total = data.total_issues || 0;

        statsEl.innerHTML = Object.entries(summary).map(([key, count]) => `
            <div class="checking-stat">
                <div class="value">${count}</div>
                <div class="label">${this.checkingTypeLabels[key] || key}</div>
            </div>
        `).join('') + `
            <div class="checking-stat checking-stat-total">
                <div class="value">${total}</div>
                <div class="label">Total de apontamentos</div>
            </div>
        `;
    },

    renderCheckingIssueList() {
        const container = document.getElementById('checking-results');
        const allIssues = this.checkingData?.issues || [];

        this.updateCheckingResultCount(
            this.filterCheckingIssues(allIssues).length,
            allIssues.length
        );

        if (!allIssues.length) {
            container.innerHTML = '<div class="card empty-state">Nenhuma inconsistência encontrada nos critérios selecionados.</div>';
            return;
        }

        const filteredIssues = this.filterCheckingIssues(allIssues);
        if (!filteredIssues.length) {
            container.innerHTML = '<div class="card empty-state">Nenhum apontamento corresponde aos filtros selecionados.</div>';
            return;
        }

        container.innerHTML = filteredIssues
            .map(issue => this.renderCheckingIssue(issue))
            .join('');

        this.bindAddressAutocomplete(container);
    },

    removeCheckingIssueById(issueId) {
        if (!this.checkingData?.issues) return false;

        const index = this.checkingData.issues.findIndex(item => item.id === issueId);
        if (index < 0) return false;

        const [issue] = this.checkingData.issues.splice(index, 1);
        this.decrementCheckingSummary(issue?.check_type);
        this.checkingData.total_issues = Math.max(0, (this.checkingData.total_issues || 0) - 1);

        this.renderCheckingResults(this.checkingData);
        return true;
    },

    removeCheckingIssue(index) {
        const issue = this.checkingData?.issues?.[index];
        if (!issue) return false;
        return this.removeCheckingIssueById(issue.id);
    },

    isSameCheckingPlayer(issue, source, screenId) {
        return issue.source === source && Number(issue.screen_id) === Number(screenId);
    },

    decrementCheckingSummary(checkType) {
        if (!checkType || !this.checkingData?.summary) return;
        if (this.checkingData.summary[checkType] > 0) {
            this.checkingData.summary[checkType]--;
        }
    },

    incrementCheckingSummary(checkType) {
        if (!checkType) return;
        if (!this.checkingData.summary) this.checkingData.summary = {};
        this.checkingData.summary[checkType] = (this.checkingData.summary[checkType] || 0) + 1;
    },

    removeCheckingIssuesForPlayer(source, screenId) {
        if (!this.checkingData?.issues) return 0;

        const remaining = [];
        let removed = 0;

        for (const item of this.checkingData.issues) {
            if (this.isSameCheckingPlayer(item, source, screenId)) {
                this.decrementCheckingSummary(item.check_type);
                removed++;
            } else {
                remaining.push(item);
            }
        }

        this.checkingData.issues = remaining;
        this.checkingData.total_issues = Math.max(0, (this.checkingData.total_issues || 0) - removed);
        return removed;
    },

    addCheckingIssues(issues = []) {
        if (!this.checkingData || !issues.length) return;

        for (const issue of issues) {
            this.checkingData.issues.push(issue);
            this.incrementCheckingSummary(issue.check_type);
            this.checkingData.total_issues = (this.checkingData.total_issues || 0) + 1;
        }
    },

    async refreshCheckingPlayer(source, screenId, meta = {}) {
        const type = document.getElementById('checking-type').value;
        const params = new URLSearchParams({
            source,
            screen_id: String(screenId),
            geocode_limit: '10',
        });
        if (type) params.set('types', type);

        return this.fetch(`/checking/screen?${params.toString()}`, {}, meta);
    },

    addressComparisonFields: [
        '_full_address', 'street', 'street_number', 'complement',
        'neighborhood', 'city', 'state', 'postal_code', 'country',
        'latitude', 'longitude',
    ],

    currentRegistrationFields: [
        'postal_code', 'neighborhood', 'city', 'state', 'country',
        'street', 'street_number', 'complement',
    ],

    editableAddressFields: ['street', 'street_number', 'complement', 'postal_code', 'neighborhood', 'city', 'state', 'country'],

    renderAddressFieldBlock(title, data) {
        if (!data) return '';

        const labels = data._labels || {};
        const keys = Object.keys(data).filter(key => key !== '_labels' && data[key] != null && data[key] !== '');
        if (!keys.length) return '';

        return `
            <div class="checking-fields-block">
                <strong>${title}</strong>
                <dl class="checking-fields">
                    ${keys.map(key => `
                        <div class="checking-field-row">
                            <dt>${this.escapeHtml(labels[key] || this.getAddressFieldLabel(key))}</dt>
                            <dd>${this.escapeHtml(String(data[key]))}</dd>
                        </div>
                    `).join('')}
                </dl>
            </div>
        `;
    },

    renderCurrentRegistrationBlock(issue) {
        const data = issue.current || {};
        const labels = data._labels || {};

        if (!this.isAddressIssue(issue) || issue.check_type === 'geo_mismatch') {
            return this.renderAddressFieldBlock('Cadastro atual', data);
        }

        const fields = this.currentRegistrationFields.filter(field => {
            if (field === 'complement') {
                const value = data[field];
                return value != null && value !== '';
            }
            return true;
        });

        return `
            <div class="checking-fields-block">
                <strong>Cadastro atual</strong>
                <dl class="checking-fields">
                    ${fields.map(key => {
                        const value = data[key];
                        const isEmpty = value == null || value === '';
                        const display = isEmpty
                            ? 'Não cadastrado'
                            : String(value);

                        return `
                            <div class="checking-field-row${isEmpty ? ' checking-field-empty' : ''}">
                                <dt>${this.escapeHtml(labels[key] || this.getAddressFieldLabel(key))}</dt>
                                <dd${isEmpty ? ' class="checking-field-missing"' : ''}>${this.escapeHtml(display)}</dd>
                            </div>
                        `;
                    }).join('')}
                </dl>
            </div>
        `;
    },

    formatSuggestedAddressSummary(suggested = {}) {
        if (!suggested) return '';

        const labels = suggested._labels || {};
        const parts = Object.keys(suggested)
            .filter(key => key !== '_labels' && suggested[key] != null && suggested[key] !== '')
            .map(key => `${labels[key] || this.getAddressFieldLabel(key)}: ${suggested[key]}`);

        return parts.join(' · ');
    },

    renderLegacyAddressComparison(issue) {
        if (!this.isAddressIssue(issue) || !issue.legacy_address) return '';

        const legacyLabel = issue.legacy_address_label || 'Endereço cadastrado (address)';
        const suggestedLine = this.formatSuggestedAddressSummary(issue.suggested);
        const suggestedLabel = issue.check_type === 'geo_mismatch'
            ? 'Endereço pelas coordenadas'
            : 'Correção sugerida';

        return `
            <div class="checking-legacy-comparison">
                <div class="checking-legacy-row">
                    <div class="checking-legacy-label">${this.escapeHtml(legacyLabel)}</div>
                    <div class="checking-legacy-value">${this.escapeHtml(issue.legacy_address)}</div>
                </div>
                ${suggestedLine ? `
                    <div class="checking-legacy-row differs">
                        <div class="checking-legacy-label">${this.escapeHtml(suggestedLabel)}</div>
                        <div class="checking-legacy-value">${this.escapeHtml(suggestedLine)}</div>
                    </div>
                ` : ''}
            </div>
        `;
    },

    isAddressIssue(issue) {
        return ['address_components', 'address_street', 'geo_mismatch', 'address_incomplete', 'missing_address']
            .includes(issue.check_type);
    },

    isResolutionIssue(issue) {
        return ['invalid_resolution', 'resolution_parse'].includes(issue.check_type);
    },

    isDimensionIssue(issue) {
        return ['invalid_dimensions', 'dimension_conversion'].includes(issue.check_type);
    },

    needsManualNumber(issue) {
        if (!this.isAddressIssue(issue) || issue.check_type === 'geo_mismatch') return false;
        const current = issue.current || {};
        return !current.street_number;
    },

    needsStreetChoice(issue) {
        return issue.street_db_empty === true
            && issue.street_needs_choice === true
            && (issue.street_options?.length ?? 0) > 0;
    },

    getCheckingStreetChoice(issueId) {
        const card = this.getCheckingIssueCard(issueId);
        const selected = card?.querySelector('.checking-street-choice-input:checked');
        if (!selected) return '';

        if (selected.dataset.source === 'manual') {
            return card?.querySelector('.checking-street-choice-manual')?.value.trim() || '';
        }

        return selected.value?.trim() || '';
    },

    getCheckingStreetSource(issueId) {
        const card = this.getCheckingIssueCard(issueId);
        const selected = card?.querySelector('.checking-street-choice-input:checked');
        return selected?.dataset?.source || '';
    },

    renderStreetChoice(issue) {
        const options = issue.street_options || [];
        if (!options.length) return '';

        const issueId = this.escapeHtml(issue.id);
        const defaultSource = issue.street_default_source;
        const hint = options.length > 1
            ? (issue.street_similar
                ? 'Os logradouros abaixo parecem equivalentes. Escolha qual valor gravar ou digite outro.'
                : 'Os logradouros divergem entre o cadastro e a geolocalização. Escolha qual valor gravar ou digite outro.')
            : 'Confirme o logradouro a gravar ou digite outro manualmente.';
        const manualInputId = `checking-street-choice-manual-${issueId}`;

        return `
            <div class="checking-fields-block checking-street-choice">
                <strong>Logradouro</strong>
                <p class="form-hint">${hint}</p>
                <div class="checking-street-choice-list">
                    ${options.map((option, index) => {
                        const checked = defaultSource
                            ? option.source === defaultSource
                            : index === 0;
                        const inputId = `checking-street-choice-${issueId}-${index}`;
                        return `
                            <div class="checking-street-choice-option">
                                <input
                                    type="radio"
                                    id="${inputId}"
                                    class="checking-street-choice-input"
                                    name="checking-street-choice-${issueId}"
                                    value="${this.escapeHtml(option.value)}"
                                    data-source="${this.escapeHtml(option.source)}"
                                    ${checked ? 'checked' : ''}
                                >
                                <label for="${inputId}" class="checking-street-choice-body">
                                    <span class="checking-street-choice-caption">${this.escapeHtml(option.label)}</span>
                                    <span class="checking-street-choice-value">${this.escapeHtml(option.value)}</span>
                                </label>
                            </div>
                        `;
                    }).join('')}
                    <div class="checking-street-choice-option checking-street-choice-manual-option">
                        <input
                            type="radio"
                            id="checking-street-choice-${issueId}-manual"
                            class="checking-street-choice-input"
                            name="checking-street-choice-${issueId}"
                            value=""
                            data-source="manual"
                        >
                        <div class="checking-street-choice-body">
                            <label for="checking-street-choice-${issueId}-manual" class="checking-street-choice-caption">Outro logradouro (digitar)</label>
                            <input
                                type="text"
                                id="${manualInputId}"
                                class="checking-street-choice-manual"
                                placeholder="Ex: Avenida Paulista"
                                disabled
                            >
                        </div>
                    </div>
                </div>
            </div>
        `;
    },

    getEditableAddressFields(issue) {
        const current = issue.current || {};
        const suggested = issue.suggested || {};

        if (this.needsStreetChoice(issue)) {
            if (issue.check_type === 'address_street') {
                return [];
            }
        }

        if (issue.check_type === 'address_street') {
            const streetEmpty = issue.street_db_empty === true;
            const hasStreetSuggestion = suggested.street != null && suggested.street !== '';
            return streetEmpty && hasStreetSuggestion && !this.needsStreetChoice(issue) ? ['street'] : [];
        }

        if (['address_components', 'address_incomplete', 'missing_address'].includes(issue.check_type)) {
            return this.editableAddressFields.filter(field => {
                if (field === 'street') return false;
                const currentValue = current[field];
                const suggestedValue = suggested[field];
                const isEmpty = currentValue == null || currentValue === '';
                const hasSuggestion = suggestedValue != null && suggestedValue !== '';
                const differs = hasSuggestion && !isEmpty
                    && this.normalizeComparisonValue(currentValue) !== this.normalizeComparisonValue(suggestedValue);
                if (field === 'street_number' || field === 'complement') {
                    return isEmpty && hasSuggestion;
                }
                return isEmpty || differs;
            });
        }

        return this.editableAddressFields.filter(field => suggested[field] != null && suggested[field] !== '');
    },

    needsEditableAddressSuggestions(issue) {
        if (!this.isAddressIssue(issue) || issue.check_type === 'geo_mismatch') return false;
        return this.needsStreetChoice(issue) || this.getEditableAddressFields(issue).length > 0;
    },

    renderEditableAddressSuggestions(issue) {
        const fields = this.getEditableAddressFields(issue);
        const streetChoiceHtml = this.needsStreetChoice(issue) ? this.renderStreetChoice(issue) : '';
        if (!fields.length && !streetChoiceHtml) return '';

        const suggested = issue.suggested || {};
        const current = issue.current || {};
        const labels = { ...(suggested._labels || {}), ...(current._labels || {}) };
        const lookupContext = {
            city: current.city || suggested.city || '',
            state: current.state || suggested.state || '',
        };

        const fieldsHtml = fields.length ? `
                <div class="checking-manual-grid">
                    ${fields.map(field => {
                        const currentValue = current[field];
                        const suggestedValue = suggested[field];
                        const hasCurrent = currentValue != null && currentValue !== '';
                        const hasSuggested = suggestedValue != null && suggestedValue !== '';
                        const differs = hasSuggested && hasCurrent
                            && this.normalizeComparisonValue(currentValue) !== this.normalizeComparisonValue(suggestedValue);
                        let rawValue = hasCurrent ? currentValue : (suggestedValue ?? '');
                        if (field === 'street' && this.isInvalidStreetSuggestion(suggested, current)) {
                            rawValue = current.street ?? '';
                        } else if (differs) {
                            rawValue = suggestedValue;
                        }

                        const inputId = `checking-addr-${issue.id}-${field}`;
                        const inputHtml = ['city', 'neighborhood'].includes(field)
                            ? this.renderAddressAutocompleteInput({
                                field,
                                inputId,
                                value: rawValue,
                                dataField: field,
                                context: lookupContext,
                            })
                            : `<input
                                type="text"
                                id="${inputId}"
                                class="checking-address-edit"
                                data-field="${this.escapeHtml(field)}"
                                value="${this.escapeHtml(String(rawValue))}"
                            >`;

                        return `
                        <div class="form-group">
                            <label for="${inputId}">${this.escapeHtml(labels[field] || this.getAddressFieldLabel(field))}</label>
                            ${inputHtml}
                        </div>
                    `;
                    }).join('')}
                </div>
        ` : '';

        return `
            <div class="checking-fields-block checking-editable-suggestions">
                ${fields.length ? '<strong>Correção sugerida</strong>' : ''}
                ${fields.length ? '<p class="form-hint">Revise e edite os valores sugeridos antes de aplicar.</p>' : ''}
                ${streetChoiceHtml}
                ${fieldsHtml}
            </div>
        `;
    },

    getCheckingIssueCard(issueId) {
        const selector = typeof CSS !== 'undefined' && CSS.escape
            ? `.checking-issue[data-issue-id="${CSS.escape(issueId)}"]`
            : `.checking-issue[data-issue-id="${issueId.replace(/"/g, '\\"')}"]`;
        return document.querySelector(selector);
    },

    getCheckingAddressEdits(issueId) {
        const card = this.getCheckingIssueCard(issueId);
        if (!card) return {};

        const edits = {};
        card.querySelectorAll('.checking-address-edit').forEach(input => {
            const field = input.dataset.field;
            const value = input.value.trim();
            if (field && value) {
                edits[field] = value;
            }
        });

        return edits;
    },

    mergeSuggestedWithEdits(issue, issueId) {
        return {
            ...this.cleanSuggestedPayload(issue.suggested),
            ...this.getCheckingAddressEdits(issueId),
        };
    },

    isInvalidStreetSuggestion(suggested = {}, current = {}) {
        const street = suggested.street;
        if (street == null || street === '') return false;

        const neighborhood = suggested.neighborhood ?? current.neighborhood;
        if (neighborhood == null || neighborhood === '') return false;

        return this.normalizeComparisonValue(street) === this.normalizeComparisonValue(neighborhood);
    },

    buildAddressApplyPayload(issue, issueId) {
        const merged = {
            ...this.mergeSuggestedWithEdits(issue, issueId),
            ...this.getCheckingManualPayload(issueId),
        };
        const current = issue.current || {};
        const suggested = {};
        const manual = {};

        if (this.needsStreetChoice(issue)) {
            const streetValue = this.getCheckingStreetChoice(issueId);
            const streetSource = this.getCheckingStreetSource(issueId);
            if (streetValue) {
                if (streetSource === 'manual') {
                    manual.street = streetValue;
                } else {
                    suggested.street = streetValue;
                }
            }
        }

        Object.entries(merged).forEach(([key, value]) => {
            if (value == null || String(value).trim() === '') return;
            if (key === '_labels' || key === '_full_address') return;
            if (key === 'street_number' && current.street_number) return;

            const currentValue = current[key];
            const hasCurrent = currentValue != null && String(currentValue).trim() !== '';
            const dbStreetEmpty = issue.street_db_empty === true;

            if (key === 'street') {
                if (!dbStreetEmpty && hasCurrent) return;
                if (this.needsStreetChoice(issue)) return;
                const neighborhood = merged.neighborhood ?? current.neighborhood;
                if (neighborhood && this.normalizeComparisonValue(value) === this.normalizeComparisonValue(neighborhood)) {
                    return;
                }
            } else if (hasCurrent) {
                if (this.normalizeComparisonValue(value) === this.normalizeComparisonValue(currentValue)) {
                    return;
                }
            }

            if (key === 'street_number' || key === 'complement') {
                manual[key] = value;
            } else {
                suggested[key] = value;
            }
        });

        if (issue.street_db_empty === true && !this.needsStreetChoice(issue)) {
            const streetFromCurrent = issue.current?.street?.trim();
            if (streetFromCurrent && !suggested.street && !manual.street) {
                suggested.street = streetFromCurrent;
            }
        }

        return { suggested, manual };
    },

    normalizeComparisonValue(value) {
        if (value === null || value === undefined) return '';
        return String(value).trim().toLowerCase();
    },

    geoSelectableFields: [
        'street', 'street_number', 'complement',
        'neighborhood', 'city', 'state', 'postal_code', 'country',
    ],

    getGeoMismatchCard(issueId) {
        return this.getCheckingIssueCard(issueId);
    },

    getGeoSelectableFields(issue) {
        if (issue.selectable_fields?.length) {
            return issue.selectable_fields;
        }

        const cadastro = issue.current || {};
        const geo = issue.suggested || {};

        return this.geoSelectableFields.filter(key => {
            const geoValue = geo[key];
            if (geoValue == null || geoValue === '') return false;
            const cadastroValue = cadastro[key] ?? '';
            return this.normalizeComparisonValue(cadastroValue) !== this.normalizeComparisonValue(geoValue);
        });
    },

    getCheckingGeoMode(issueId) {
        const card = this.getGeoMismatchCard(issueId);
        const checked = card?.querySelector('.checking-geo-mode-input:checked');
        return checked?.value || 'address';
    },

    toggleGeoMismatchMode(input) {
        const card = input.closest('.checking-issue');
        const comparison = card?.querySelector('.checking-geo-comparison');
        if (!comparison) return;

        const isCoordinates = input.value === 'coordinates';
        comparison.querySelector('.checking-geo-address-panel')?.classList.toggle('is-hidden', isCoordinates);
        comparison.querySelector('.checking-geo-coordinates-panel')?.classList.toggle('is-hidden', !isCoordinates);
        card?.querySelector('.checking-editable-suggestions')?.classList.toggle('is-hidden', isCoordinates);
    },

    supportsCoordinateCorrection(issue) {
        return issue.check_type === 'geo_mismatch' || issue.can_correct_coordinates === true;
    },

    renderAddressGeoCorrection(issue) {
        if (!issue.can_correct_coordinates) return '';

        const cadastro = issue.current || {};
        const forward = issue.forward_coordinates || {};
        const issueIdAttr = this.escapeHtml(issue.id);
        const modeName = `checking-geo-mode-${issueIdAttr}`;
        const hasCadastroCoords = cadastro.latitude != null && cadastro.longitude != null;
        const hasForwardCoords = forward.latitude != null && forward.longitude != null;
        const initialLat = forward.latitude ?? cadastro.latitude ?? '';
        const initialLng = forward.longitude ?? cadastro.longitude ?? '';

        const coordinateRows = hasCadastroCoords ? ['latitude', 'longitude'].map(key => {
            const left = cadastro[key] ?? '—';
            const initial = forward[key] ?? cadastro[key] ?? '';
            const label = key === 'latitude' ? 'Latitude' : 'Longitude';
            return `
                <div class="checking-geo-row differs">
                    <div class="checking-geo-select"></div>
                    <div class="checking-geo-label">${label}</div>
                    <div class="checking-geo-cadastro">${this.escapeHtml(String(left))}</div>
                    <div class="checking-geo-geocode checking-geo-selected-${key === 'latitude' ? 'lat' : 'lng'}">${this.escapeHtml(String(initial))}</div>
                </div>
            `;
        }).join('') : '';

        return `
            <div class="checking-geo-comparison checking-address-geo-correction" data-issue-id="${issueIdAttr}">
                <div class="checking-geo-mode">
                    <p class="form-hint checking-geo-mode-hint">Se o endereço cadastrado estiver correto, a divergência pode ser causada por coordenadas imprecisas. Corrija a geolocalização no mapa ou use <strong>Ignorar</strong> para manter o cadastro.</p>
                    <label class="checking-geo-mode-option">
                        <input
                            type="radio"
                            class="checking-geo-mode-input"
                            name="${modeName}"
                            value="address"
                            checked
                        >
                        Corrigir endereço (sugestão automática)
                    </label>
                    <label class="checking-geo-mode-option">
                        <input
                            type="radio"
                            class="checking-geo-mode-input"
                            name="${modeName}"
                            value="coordinates"
                        >
                        Corrigir geolocalização no mapa
                    </label>
                </div>
                <div class="checking-geo-coordinates-panel is-hidden">
                    <div class="checking-geo-toolbar">
                        <p class="form-hint">Posicione o ponto no endereço cadastrado${forward.display_name ? `: ${this.escapeHtml(forward.display_name)}` : ''}.</p>
                        <div class="checking-geo-map-actions">
                            <button
                                type="button"
                                class="btn btn-secondary btn-sm checking-geo-map-btn"
                                data-issue-id="${issueIdAttr}"
                            >Visualizar no mapa</button>
                        </div>
                    </div>
                    <input type="hidden" class="checking-geo-coord-lat" value="${this.escapeHtml(String(initialLat))}">
                    <input type="hidden" class="checking-geo-coord-lng" value="${this.escapeHtml(String(initialLng))}">
                    ${coordinateRows ? `
                        <div class="checking-geo-head">
                            <div></div>
                            <div>Campo</div>
                            <div>Cadastro atual</div>
                            <div>Coordenadas selecionadas</div>
                        </div>
                        ${coordinateRows}
                    ` : '<p class="checking-geo-empty form-hint">Coordenadas indisponíveis. Use o mapa para selecionar a localização.</p>'}
                </div>
            </div>
        `;
    },

    getCheckingGeoSelection(issueId, issue) {
        const card = this.getGeoMismatchCard(issueId);
        const geo = issue.suggested || {};
        const correctionMode = this.getCheckingGeoMode(issueId);
        const forward = issue.forward_coordinates || {};

        if (correctionMode === 'coordinates') {
            const coordinates = this.getCheckingGeoCoordinates(issueId, issue);
            return {
                correction_mode: 'coordinates',
                suggested: {},
                selected_fields: [],
                coordinates,
            };
        }

        const suggested = {};
        const selectedFields = [];

        if (!card) {
            return { correction_mode: 'address', suggested, selected_fields: selectedFields, coordinates: null };
        }

        card.querySelectorAll('.checking-geo-field-select:checked').forEach(checkbox => {
            const field = checkbox.dataset.field;
            const editInput = card.querySelector(`.checking-geo-edit[data-field="${field}"]`);
            let value = editInput?.value.trim() || geo[field];
            if (field === 'street' && this.needsStreetChoice(issue)) {
                value = this.getCheckingStreetChoice(issueId) || value;
            }
            if (!field || value == null || value === '') return;
            suggested[field] = value;
            selectedFields.push(field);
        });

        return { correction_mode: 'address', suggested, selected_fields: selectedFields, coordinates: null };
    },

    selectAllGeoFields(issueId, checked) {
        const card = this.getGeoMismatchCard(issueId);
        if (!card) return;
        card.querySelectorAll('.checking-geo-field-select').forEach(checkbox => {
            checkbox.checked = checked;
        });
    },

    renderGeoComparison(issue) {
        const cadastro = issue.current || {};
        const geo = issue.suggested || {};
        const forward = issue.forward_coordinates || {};
        const selectable = new Set(this.getGeoSelectableFields(issue));
        const issueIdAttr = this.escapeHtml(issue.id);
        const hasForwardCoords = forward.latitude != null && forward.longitude != null;
        const hasCadastroCoords = cadastro.latitude != null && cadastro.longitude != null;
        const canCorrectCoordinates = hasForwardCoords || hasCadastroCoords;
        const labels = {
            ...(cadastro._labels || {}),
            ...(geo._labels || {}),
            _full_address: 'Endereço completo',
            latitude: 'Latitude',
            longitude: 'Longitude',
        };
        const lookupContext = {
            city: geo.city || cadastro.city || '',
            state: geo.state || cadastro.state || '',
        };

        const rows = this.addressComparisonFields
            .filter(key => key !== 'latitude' && key !== 'longitude')
            .filter(key => {
                const left = cadastro[key];
                const right = geo[key];
                return (left != null && left !== '') || (right != null && right !== '');
            })
            .map(key => {
                const left = cadastro[key] ?? '—';
                const right = geo[key] ?? '—';
                const differs = this.normalizeComparisonValue(left) !== this.normalizeComparisonValue(right);
                const canSelect = differs && selectable.has(key);
                const isEditableGeo = this.editableAddressFields.includes(key);
                const geoDisplay = canSelect && isEditableGeo
                    ? this.renderAddressAutocompleteInput({
                        field: key,
                        inputId: `checking-geo-${issue.id}-${key}`,
                        value: right === '—' ? '' : right,
                        inputClass: 'checking-geo-edit checking-address-edit',
                        dataField: key,
                        context: lookupContext,
                    })
                    : this.escapeHtml(String(right));

                return `
                    <div class="checking-geo-row${differs ? ' differs' : ''}">
                        <div class="checking-geo-select">
                            ${canSelect ? `
                                <input
                                    type="checkbox"
                                    class="checking-geo-field-select"
                                    data-field="${this.escapeHtml(key)}"
                                    checked
                                    aria-label="Corrigir ${this.escapeHtml(labels[key] || this.getAddressFieldLabel(key))}"
                                >
                            ` : ''}
                        </div>
                        <div class="checking-geo-label">${this.escapeHtml(labels[key] || this.getAddressFieldLabel(key))}</div>
                        <div class="checking-geo-cadastro">${this.escapeHtml(String(left))}</div>
                        <div class="checking-geo-geocode">${geoDisplay}</div>
                    </div>
                `;
            }).join('');

        const coordinateRows = hasForwardCoords || cadastro.latitude != null ? ['latitude', 'longitude'].map(key => {
            const left = cadastro[key] ?? '—';
            const initial = forward[key] ?? cadastro[key] ?? '';
            return `
                <div class="checking-geo-row differs">
                    <div class="checking-geo-select"></div>
                    <div class="checking-geo-label">${this.escapeHtml(labels[key])}</div>
                    <div class="checking-geo-cadastro">${this.escapeHtml(String(left))}</div>
                    <div class="checking-geo-geocode checking-geo-selected-${key === 'latitude' ? 'lat' : 'lng'}">${this.escapeHtml(String(initial))}</div>
                </div>
            `;
        }).join('') : '';

        const initialLat = forward.latitude ?? cadastro.latitude ?? '';
        const initialLng = forward.longitude ?? cadastro.longitude ?? '';

        if (!rows && !coordinateRows) return '';

        const selectableCount = selectable.size;
        const modeName = `checking-geo-mode-${issueIdAttr}`;

        return `
            <div class="checking-geo-comparison" data-issue-id="${issueIdAttr}">
                <div class="checking-geo-mode">
                    <p class="form-hint checking-geo-mode-hint">Se o endereço cadastrado estiver correto e apenas as coordenadas estiverem imprecisas, use <strong>Ignorar</strong> para manter o cadastro sem alterações.</p>
                    <label class="checking-geo-mode-option">
                        <input
                            type="radio"
                            class="checking-geo-mode-input"
                            name="${modeName}"
                            value="address"
                            checked
                        >
                        Corrigir endereço (dados divergentes)
                    </label>
                    <label class="checking-geo-mode-option${canCorrectCoordinates ? '' : ' is-disabled'}">
                        <input
                            type="radio"
                            class="checking-geo-mode-input"
                            name="${modeName}"
                            value="coordinates"
                            ${canCorrectCoordinates ? '' : 'disabled'}
                        >
                        Corrigir latitude e longitude
                    </label>
                </div>
                <div class="checking-geo-address-panel${rows ? '' : ' is-hidden'}">
                    <div class="checking-geo-toolbar">
                        <p class="form-hint">Marque os campos divergentes que deseja atualizar com os dados identificados pelas coordenadas.</p>
                        ${selectableCount ? `
                            <div class="checking-geo-actions">
                                <button type="button" class="btn btn-secondary btn-sm" onclick="App.selectAllGeoFields('${this.escapeJsString(issue.id)}', true)">Selecionar todos</button>
                                <button type="button" class="btn btn-secondary btn-sm" onclick="App.selectAllGeoFields('${this.escapeJsString(issue.id)}', false)">Limpar seleção</button>
                            </div>
                        ` : ''}
                    </div>
                    ${rows ? `
                        <div class="checking-geo-head">
                            <div>Corrigir</div>
                            <div>Campo</div>
                            <div>Cadastro atual</div>
                            <div>Endereço pelas coordenadas</div>
                        </div>
                        ${rows}
                    ` : '<p class="checking-geo-empty form-hint">Nenhum campo de endereço divergente identificado.</p>'}
                    ${this.needsStreetChoice(issue) ? this.renderStreetChoice(issue) : ''}
                </div>
                <div class="checking-geo-coordinates-panel is-hidden">
                    <div class="checking-geo-toolbar">
                        <p class="form-hint">Atualizar latitude e longitude com o ponto geocodificado a partir do endereço cadastrado${forward.display_name ? `: ${this.escapeHtml(forward.display_name)}` : ''}.</p>
                        <div class="checking-geo-map-actions">
                            <button
                                type="button"
                                class="btn btn-secondary btn-sm checking-geo-map-btn"
                                data-issue-id="${issueIdAttr}"
                            >Visualizar no mapa</button>
                        </div>
                    </div>
                    <input type="hidden" class="checking-geo-coord-lat" value="${this.escapeHtml(String(initialLat))}">
                    <input type="hidden" class="checking-geo-coord-lng" value="${this.escapeHtml(String(initialLng))}">
                    ${coordinateRows ? `
                        <div class="checking-geo-head">
                            <div></div>
                            <div>Campo</div>
                            <div>Cadastro atual</div>
                            <div>Coordenadas selecionadas</div>
                        </div>
                        ${coordinateRows}
                    ` : '<p class="checking-geo-empty form-hint">Coordenadas indisponíveis. Use o mapa para selecionar a localização.</p>'}
                </div>
            </div>
        `;
    },

    getCheckingGeoCoordinates(issueId, issue) {
        const card = this.getGeoMismatchCard(issueId);
        const forward = issue.forward_coordinates || {};
        const cadastro = issue.current || {};
        const latRaw = card?.querySelector('.checking-geo-coord-lat')?.value;
        const lngRaw = card?.querySelector('.checking-geo-coord-lng')?.value;

        const latitude = latRaw !== '' && latRaw != null
            ? parseFloat(latRaw)
            : (forward.latitude ?? cadastro.latitude);
        const longitude = lngRaw !== '' && lngRaw != null
            ? parseFloat(lngRaw)
            : (forward.longitude ?? cadastro.longitude);

        return { latitude, longitude };
    },

    applyGeoMapSelection(issueId, coords) {
        const card = this.getGeoMismatchCard(issueId);
        if (!card || coords?.latitude == null || coords?.longitude == null) return;

        const lat = Number(coords.latitude).toFixed(6);
        const lng = Number(coords.longitude).toFixed(6);
        const latInput = card.querySelector('.checking-geo-coord-lat');
        const lngInput = card.querySelector('.checking-geo-coord-lng');
        if (latInput) latInput.value = lat;
        if (lngInput) lngInput.value = lng;

        const latDisplay = card.querySelector('.checking-geo-selected-lat');
        const lngDisplay = card.querySelector('.checking-geo-selected-lng');
        if (latDisplay) latDisplay.textContent = lat;
        if (lngDisplay) lngDisplay.textContent = lng;
    },

    updateGeoMapSelectionDisplay(lat, lng) {
        const latEl = document.getElementById('geo-map-selected-lat');
        const lngEl = document.getElementById('geo-map-selected-lng');
        if (latEl) latEl.textContent = Number(lat).toFixed(6);
        if (lngEl) lngEl.textContent = Number(lng).toFixed(6);
    },

    setGeoMapSelection(lat, lng) {
        this._geoMapSelection = { latitude: lat, longitude: lng };
        this._geoMapSelectedMarker?.setLatLng([lat, lng]);
        this.updateGeoMapSelectionDisplay(lat, lng);
    },

    destroyGeoMapPicker() {
        if (this._geoMap) {
            this._geoMap.off();
            this._geoMap.remove();
            this._geoMap = null;
        }
        this._geoMapSelectedMarker = null;
        this._geoMapSelection = null;
    },

    async searchGeoMapAddress() {
        const query = document.getElementById('geo-map-search')?.value.trim();
        if (!query) {
            this.toast('Informe um endereço para buscar.', 'error');
            return;
        }

        try {
            const data = await this.fetch(
                `/checking/geocode?q=${encodeURIComponent(query)}`,
                {},
                { skipLoading: true }
            );
            const lat = data.latitude;
            const lng = data.longitude;
            this.setGeoMapSelection(lat, lng);
            this._geoMap?.setView([lat, lng], 17);
        } catch (error) {
            this.toast(error.message || 'Endereço não encontrado.', 'error');
        }
    },

    initGeoMapPicker({ selection, cadastro, forward, defaultQuery }) {
        if (typeof L === 'undefined') {
            this.toast('Biblioteca de mapas não carregada.', 'error');
            return;
        }

        this.destroyGeoMapPicker();

        const mapEl = document.getElementById('geo-map-picker');
        if (!mapEl) return;

        const cadLat = parseFloat(cadastro.latitude);
        const cadLng = parseFloat(cadastro.longitude);
        const fwdLat = forward.latitude != null ? parseFloat(forward.latitude) : null;
        const fwdLng = forward.longitude != null ? parseFloat(forward.longitude) : null;
        let selLat = parseFloat(selection.latitude);
        let selLng = parseFloat(selection.longitude);

        if (Number.isNaN(selLat) || Number.isNaN(selLng)) {
            if (fwdLat != null && fwdLng != null) {
                selLat = fwdLat;
                selLng = fwdLng;
            } else if (!Number.isNaN(cadLat) && !Number.isNaN(cadLng)) {
                selLat = cadLat;
                selLng = cadLng;
            } else {
                selLat = -23.5505;
                selLng = -46.6333;
            }
        }

        this._geoMapSelection = { latitude: selLat, longitude: selLng };

        const map = L.map(mapEl, { scrollWheelZoom: true });
        this._geoMap = map;

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            maxZoom: 19,
        }).addTo(map);

        const boundsPoints = [];

        if (!Number.isNaN(cadLat) && !Number.isNaN(cadLng)) {
            L.circleMarker([cadLat, cadLng], {
                radius: 8,
                color: '#2563eb',
                fillColor: '#2563eb',
                fillOpacity: 0.9,
                weight: 2,
            }).addTo(map).bindPopup('Cadastro atual');
            boundsPoints.push([cadLat, cadLng]);
        }

        if (fwdLat != null && fwdLng != null && !Number.isNaN(fwdLat) && !Number.isNaN(fwdLng)) {
            L.circleMarker([fwdLat, fwdLng], {
                radius: 8,
                color: '#16a34a',
                fillColor: '#16a34a',
                fillOpacity: 0.9,
                weight: 2,
            }).addTo(map).bindPopup('Sugerido pelo endereço');
            boundsPoints.push([fwdLat, fwdLng]);
        }

        this._geoMapSelectedMarker = L.marker([selLat, selLng], {
            draggable: true,
            autoPan: true,
            icon: L.divIcon({
                className: 'geo-map-selection-marker-wrap',
                html: `<svg class="geo-map-crosshair" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
                    <circle cx="16" cy="16" r="9" fill="none" stroke="#ffffff" stroke-width="3"></circle>
                    <circle cx="16" cy="16" r="9" fill="none" stroke="#dc2626" stroke-width="1.5"></circle>
                    <path d="M16 4v6M16 22v6M4 16h6M22 16h6" stroke="#ffffff" stroke-width="3" stroke-linecap="round"></path>
                    <path d="M16 4v6M16 22v6M4 16h6M22 16h6" stroke="#dc2626" stroke-width="1.5" stroke-linecap="round"></path>
                    <circle cx="16" cy="16" r="2.5" fill="#ffffff"></circle>
                    <circle cx="16" cy="16" r="1.5" fill="#dc2626"></circle>
                </svg>`,
                iconSize: [32, 32],
                iconAnchor: [16, 16],
            }),
        }).addTo(map).bindPopup('Seleção — arraste a mira ou clique no mapa');
        this._geoMapSelectedMarker.on('dragend', () => {
            const { lat, lng } = this._geoMapSelectedMarker.getLatLng();
            this.setGeoMapSelection(lat, lng);
        });
        boundsPoints.push([selLat, selLng]);

        if (boundsPoints.length === 1) {
            map.setView(boundsPoints[0], 16);
        } else {
            map.fitBounds(L.latLngBounds(boundsPoints), { padding: [48, 48], maxZoom: 16 });
        }

        map.on('click', (event) => {
            const { lat, lng } = event.latlng;
            this.setGeoMapSelection(lat, lng);
        });

        const searchInput = document.getElementById('geo-map-search');
        if (searchInput && defaultQuery) {
            searchInput.value = defaultQuery;
        }
        this.updateGeoMapSelectionDisplay(selLat, selLng);

        document.getElementById('geo-map-search-btn')?.addEventListener('click', () => this.searchGeoMapAddress());
        searchInput?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                this.searchGeoMapAddress();
            }
        });

        setTimeout(() => map.invalidateSize(), 150);
    },

    openGeoMapPicker(issueId, issue) {
        const cadastro = issue.current || {};
        const forward = issue.forward_coordinates || {};
        const selection = this.getCheckingGeoCoordinates(issueId, issue);
        const defaultQuery = issue.legacy_address || cadastro._full_address || '';

        this.showModal('Selecionar localização no mapa', `
            <div class="geo-map-modal">
                <div class="geo-map-search-bar">
                    <input
                        type="text"
                        id="geo-map-search"
                        class="geo-map-search-input"
                        placeholder="Buscar endereço..."
                    >
                    <button type="button" class="btn btn-secondary btn-sm" id="geo-map-search-btn">Buscar</button>
                </div>
                <div class="geo-map-legend">
                    <span><span class="geo-legend-dot cadastro"></span> Cadastro atual</span>
                    <span><span class="geo-legend-dot sugerido"></span> Sugerido pelo endereço</span>
                    <span><span class="geo-legend-crosshair"></span> Seleção (arraste a mira ou clique)</span>
                </div>
                <div id="geo-map-picker" class="geo-map-picker"></div>
                <p class="geo-map-selection">
                    Selecionado:
                    <strong>Lat</strong> <span id="geo-map-selected-lat">—</span>
                    · <strong>Lng</strong> <span id="geo-map-selected-lng">—</span>
                </p>
                <p class="form-hint">Arraste a mira vermelha ou clique no mapa para definir latitude e longitude.</p>
            </div>
        `, [
            {
                label: 'Cancelar',
                class: 'btn-secondary',
                action: () => {
                    this.destroyGeoMapPicker();
                    this.closeModal();
                },
            },
            {
                label: 'Usar coordenadas',
                class: 'btn-primary',
                action: () => {
                    if (!this._geoMapSelection) return;
                    this.applyGeoMapSelection(issueId, this._geoMapSelection);
                    this.destroyGeoMapPicker();
                    this.closeModal();
                    this.toast('Coordenadas selecionadas no mapa.', 'success');
                },
            },
        ], { wide: true, mapModal: true });

        setTimeout(
            () => this.initGeoMapPicker({ selection, cadastro, forward, defaultQuery }),
            120
        );
    },

    needsManualResolution(issue) {
        if (!this.isResolutionIssue(issue)) return false;
        if (issue.check_type === 'invalid_resolution') return true;
        const suggested = issue.suggested || {};
        return !suggested.width && !suggested.resolution_width
            || !suggested.height && !suggested.resolution_height;
    },

    needsManualDimensions(issue) {
        if (!this.isDimensionIssue(issue)) return false;
        const suggested = issue.suggested || {};
        const current = issue.current || {};
        const missingWidth = !suggested.width_cm && !current.width_cm;
        const missingHeight = !suggested.height_cm && !current.height_cm;
        return issue.check_type === 'invalid_dimensions' || missingWidth || missingHeight;
    },

    canShowCheckingIgnore(issue) {
        return issue.check_type === 'geo_mismatch' || issue.ignorable === true;
    },

    async ignoreCheckingFix(issueId) {
        if (this.isLoading) return;

        const issue = this.checkingData?.issues?.find(item => item.id === issueId);
        if (!issue || !this.canShowCheckingIgnore(issue)) {
            this.toast('Ignorar não disponível para este item.', 'error');
            return;
        }

        const isGeo = issue.check_type === 'geo_mismatch';
        const confirmed = await this.confirmModal({
            title: isGeo ? 'Ignorar divergência' : 'Ignorar sugestão',
            body: isGeo
                ? `
                <p>Confirma que o <strong>cadastro atual está correto</strong> e não deve ser alterado?</p>
                <p class="form-hint">Esta unidade deixará de ser sinalizada por divergência entre endereço e coordenadas. A verificação só voltará se o endereço for alterado ou se você solicitar revalidação manualmente nos detalhes do player.</p>
            `
                : `
                <p>Confirma que o <strong>cadastro atual está correto</strong> e a sugestão automática está errada?</p>
                <p class="form-hint">Esta sugestão deixará de ser exibida enquanto o endereço e a geolocalização permanecerem iguais. Novos problemas ou outros campos ausentes continuarão sendo sinalizados.</p>
            `,
            confirmLabel: 'Confirmo',
            confirmClass: 'btn-secondary',
        });
        if (!confirmed) return;

        const { source, screen_id: screenId, check_type: checkType } = issue;

        await this.withLoading('Registrando ignorar...', async () => {
            const result = await this.fetch('/checking/ignore', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    source,
                    screen_id: screenId,
                    check_type: checkType,
                    reason: isGeo
                        ? 'Cadastro considerado correto pelo usuário'
                        : 'Sugestão automática considerada incorreta pelo usuário',
                }),
            }, { skipLoading: true });

            if (isGeo) {
                this.removeCheckingIssueById(issueId);
            } else {
                const recheck = await this.fetch(
                    `/checking/screen?source=${encodeURIComponent(source)}&screen_id=${screenId}&types=address_components&geocode_limit=10`,
                    {},
                    { skipLoading: true }
                );
                this.removeCheckingIssuesForPlayer(source, screenId);
                this.addCheckingIssues(recheck.issues || []);
                this.renderCheckingResults(this.checkingData);
            }

            const suppressedCount = result.suppressed_screen_ids?.length || 1;
            if (suppressedCount > 1) {
                this.toast(`Sugestão ignorada (${suppressedCount} telas da unidade).`, 'success');
            } else {
                this.toast(isGeo ? 'Divergência ignorada para esta unidade.' : 'Sugestão ignorada para esta unidade.', 'success');
            }
        }, 'write');
    },

    canShowCheckingApply(issue) {
        if (!issue.apply_action) return false;
        if (issue.check_type === 'geo_mismatch') {
            const hasAddressFields = this.getGeoSelectableFields(issue).length > 0;
            const hasCoords = issue.current?.latitude != null && issue.current?.longitude != null;
            return hasAddressFields || hasCoords;
        }
        if (issue.can_correct_coordinates) return true;
        if (this.needsEditableAddressSuggestions(issue)) return true;
        if (issue.can_apply) return true;
        if (this.needsManualNumber(issue)) return true;
        if (this.needsManualResolution(issue)) return true;
        if (this.needsManualDimensions(issue)) return true;
        return false;
    },

    renderCheckingManualFields(issue) {
        const sections = [];

        if (this.needsManualNumber(issue)) {
            const suggestedNumber = issue.suggested?.street_number || '';
            const currentComplement = issue.current?.complement || issue.suggested?.complement || '';

            sections.push(`
                <div class="checking-manual-section">
                    <p class="form-hint">Informe o número da localidade manualmente. O complemento é opcional.</p>
                    <div class="checking-manual-grid">
                        <div class="form-group">
                            <label for="checking-number-${issue.id}">Número da localidade</label>
                            <input
                                type="text"
                                id="checking-number-${issue.id}"
                                class="checking-manual-number"
                                placeholder="Ex: 123, 456A, s/n"
                                value="${this.escapeHtml(suggestedNumber)}"
                            >
                        </div>
                        <div class="form-group">
                            <label for="checking-complement-${issue.id}">Complemento <span class="optional-label">(opcional)</span></label>
                            <input
                                type="text"
                                id="checking-complement-${issue.id}"
                                class="checking-manual-complement"
                                placeholder="Apto, sala, bloco, loja..."
                                value="${this.escapeHtml(currentComplement)}"
                            >
                        </div>
                    </div>
                </div>
            `);
        }

        if (this.needsManualResolution(issue)) {
            const currentWidth = issue.current?.resolution_width || issue.suggested?.width || issue.suggested?.resolution_width || '';
            const currentHeight = issue.current?.resolution_height || issue.suggested?.height || issue.suggested?.resolution_height || '';

            sections.push(`
                <div class="checking-manual-section">
                    <p class="form-hint">Informe a resolução do player manualmente. Os valores devem ser em <strong>pixels (px)</strong>.</p>
                    <div class="checking-manual-grid">
                        <div class="form-group">
                            <label for="checking-res-width-${issue.id}">Largura (px)</label>
                            <input
                                type="number"
                                min="320"
                                max="16384"
                                step="1"
                                id="checking-res-width-${issue.id}"
                                class="checking-manual-res-width"
                                placeholder="Ex: 1920"
                                value="${this.escapeHtml(String(currentWidth))}"
                            >
                        </div>
                        <div class="form-group">
                            <label for="checking-res-height-${issue.id}">Altura (px)</label>
                            <input
                                type="number"
                                min="320"
                                max="16384"
                                step="1"
                                id="checking-res-height-${issue.id}"
                                class="checking-manual-res-height"
                                placeholder="Ex: 1080"
                                value="${this.escapeHtml(String(currentHeight))}"
                            >
                        </div>
                    </div>
                </div>
            `);
        }

        if (this.needsManualDimensions(issue)) {
            const currentWidthCm = issue.current?.width_cm || issue.suggested?.width_cm || '';
            const currentHeightCm = issue.current?.height_cm || issue.suggested?.height_cm || '';

            sections.push(`
                <div class="checking-manual-section">
                    <p class="form-hint checking-manual-cm-hint">
                        Informe as dimensões físicas do player manualmente.
                        <strong>Os valores devem ser informados em centímetros (cm).</strong>
                    </p>
                    <div class="checking-manual-grid">
                        <div class="form-group">
                            <label for="checking-dim-width-${issue.id}">Largura (cm)</label>
                            <input
                                type="number"
                                min="10"
                                max="2000"
                                step="0.01"
                                id="checking-dim-width-${issue.id}"
                                class="checking-manual-dim-width"
                                placeholder="Ex: 120,50"
                                value="${this.escapeHtml(String(currentWidthCm))}"
                            >
                        </div>
                        <div class="form-group">
                            <label for="checking-dim-height-${issue.id}">Altura (cm)</label>
                            <input
                                type="number"
                                min="10"
                                max="2000"
                                step="0.01"
                                id="checking-dim-height-${issue.id}"
                                class="checking-manual-dim-height"
                                placeholder="Ex: 68,30"
                                value="${this.escapeHtml(String(currentHeightCm))}"
                            >
                        </div>
                    </div>
                </div>
            `);
        }

        if (!sections.length) return '';

        return `<div class="checking-manual-fields">${sections.join('')}</div>`;
    },

    getCheckingManualPayload(issueId) {
        const card = this.getCheckingIssueCard(issueId);
        if (!card) return {};

        const manual = {};
        const number = card.querySelector('.checking-manual-number')?.value.trim();
        const complement = card.querySelector('.checking-manual-complement')?.value.trim();
        const resWidth = card.querySelector('.checking-manual-res-width')?.value.trim();
        const resHeight = card.querySelector('.checking-manual-res-height')?.value.trim();
        const dimWidth = card.querySelector('.checking-manual-dim-width')?.value.trim();
        const dimHeight = card.querySelector('.checking-manual-dim-height')?.value.trim();

        if (number) manual.street_number = number;
        if (complement) manual.complement = complement;
        if (resWidth) manual.resolution_width = resWidth;
        if (resHeight) manual.resolution_height = resHeight;
        if (dimWidth) manual.width_cm = dimWidth.replace(',', '.');
        if (dimHeight) manual.height_cm = dimHeight.replace(',', '.');

        return manual;
    },

    renderCheckingIssue(issue) {
        const isGeoMismatch = issue.check_type === 'geo_mismatch';
        const isAddressIssue = this.isAddressIssue(issue);
        const legacyComparisonHtml = isAddressIssue ? this.renderLegacyAddressComparison(issue) : '';
        const comparisonHtml = isGeoMismatch ? this.renderGeoComparison(issue) : '';
        const addressGeoCorrectionHtml = !isGeoMismatch ? this.renderAddressGeoCorrection(issue) : '';
        const suggestedHtml = isGeoMismatch
            ? ''
            : (this.needsEditableAddressSuggestions(issue)
                ? this.renderEditableAddressSuggestions(issue)
                : (this.needsStreetChoice(issue)
                    ? this.renderStreetChoice(issue)
                    : this.renderAddressFieldBlock('Correção sugerida', issue.suggested)));
        const currentHtml = isGeoMismatch ? '' : this.renderCurrentRegistrationBlock(issue);
        const manualHtml = this.renderCheckingManualFields(issue);
        const issueIdAttr = this.escapeHtml(issue.id);
        const applyBtn = this.canShowCheckingApply(issue)
            ? `<button type="button" class="btn btn-sm btn-icon btn-success" title="Aplicar correção" aria-label="Aplicar correção" data-checking-apply data-issue-id="${issueIdAttr}">${this.icon('check')}</button>`
            : '';
        const ignoreBtn = this.canShowCheckingIgnore(issue)
            ? `<button type="button" class="btn btn-sm btn-icon btn-secondary" title="Ignorar — manter cadastro atual" aria-label="Ignorar divergência" data-checking-ignore data-issue-id="${issueIdAttr}">${this.icon('skip')}</button>`
            : '';

        return `
            <div class="checking-issue card severity-${issue.severity}" data-issue-id="${issueIdAttr}">
                <div class="checking-issue-header">
                    <div>
                        <span class="tag tag-${issue.source}">${issue.source.toUpperCase()}</span>
                        <span class="tag tag-${issue.check_type}">${this.escapeHtml(this.checkingTypeLabels[issue.check_type] || issue.check_type)}</span>
                        <strong>${this.escapeHtml(issue.screen_label)}</strong>
                        ${issue.network ? `<small style="color:var(--text-muted)"> · ${this.escapeHtml(issue.network)}</small>` : ''}
                    </div>
                    <div class="action-group">
                        ${this.actionIcon('view', 'Visualizar player', `App.showScreenDetail('${issue.source}', ${issue.screen_id})`)}
                        ${applyBtn}
                        ${ignoreBtn}
                    </div>
                </div>
                <h4>${this.escapeHtml(issue.title)}</h4>
                <p>${this.escapeHtml(issue.message)}</p>
                ${legacyComparisonHtml}
                ${comparisonHtml}
                ${currentHtml}
                ${addressGeoCorrectionHtml}
                ${suggestedHtml}
                ${manualHtml}
            </div>
        `;
    },

    async applyCheckingFix(issueId) {
        if (this.isLoading) return;

        const issue = this.checkingData?.issues?.find(item => item.id === issueId);
        if (!issue?.apply_action) {
            this.toast('Correção não disponível para este item.', 'error');
            return;
        }

        const issueIdValue = issue.id;
        const supportsCoords = this.supportsCoordinateCorrection(issue);
        const geoSelection = supportsCoords ? this.getCheckingGeoSelection(issueIdValue, issue) : null;
        const isCoordinatesMode = geoSelection?.correction_mode === 'coordinates';
        const isGeoMismatch = issue.check_type === 'geo_mismatch';
        const addressPayload = !isGeoMismatch && !isCoordinatesMode && this.isAddressIssue(issue)
            ? this.buildAddressApplyPayload(issue, issueIdValue)
            : null;
        const suggested = isGeoMismatch || isCoordinatesMode
            ? (geoSelection?.suggested || {})
            : (addressPayload ? addressPayload.suggested : this.mergeSuggestedWithEdits(issue, issueIdValue));
        const manual = isGeoMismatch || isCoordinatesMode
            ? {}
            : (addressPayload ? addressPayload.manual : this.getCheckingManualPayload(issueIdValue));

        if (!this.canApplyCheckingFix(issue, suggested, manual, issueIdValue)) {
            this.toast(this.getCheckingApplyHint(issue), 'error');
            return;
        }

        const confirmed = await this.confirmModal({
            title: 'Confirmar correção',
            body: this.renderCheckingConfirmBody(issue, suggested, manual, issueIdValue),
            confirmLabel: 'Aplicar correção',
            confirmClass: 'btn-success',
        });
        if (!confirmed) return;

        const { source, screen_id: screenId } = issue;

        await this.withLoading('Aplicando e revalidando correção...', async () => {
            const applyResult = await this.fetch('/checking/apply', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    source,
                    screen_id: screenId,
                    action: issue.apply_action,
                    payload: supportsCoords && (isGeoMismatch || isCoordinatesMode) ? {
                        correction_mode: geoSelection.correction_mode,
                        suggested: geoSelection.suggested,
                        selected_fields: geoSelection.selected_fields,
                        coordinates: geoSelection.coordinates,
                    } : {
                        suggested,
                        manual,
                    },
                }),
            }, { skipLoading: true });

            const updatedScreenIds = applyResult.updated_screen_ids?.length
                ? applyResult.updated_screen_ids
                : [screenId];

            for (const updatedId of updatedScreenIds) {
                this.removeCheckingIssuesForPlayer(source, updatedId);
            }

            const recheck = await this.refreshCheckingPlayer(source, screenId, { skipLoading: true });
            this.addCheckingIssues(recheck.issues || []);
            this.renderCheckingResults(this.checkingData);

            const unitSuffix = updatedScreenIds.length > 1
                ? ` (${updatedScreenIds.length} telas da unidade${applyResult.unit_key ? ` ${applyResult.unit_key}` : ''})`
                : '';
            this.toast(`Correção aplicada com sucesso!${unitSuffix}`, 'success');
        }, 'write');
    },

    cleanSuggestedPayload(suggested = {}) {
        const copy = { ...suggested };
        delete copy._labels;
        return copy;
    },

    hasCheckingManualFix(issue, manual) {
        if (this.needsManualNumber(issue) && manual.street_number) return true;
        if (this.needsManualResolution(issue)) {
            if (manual.resolution_width && manual.resolution_height) return true;
        }
        if (this.needsManualDimensions(issue)) {
            if (manual.width_cm && manual.height_cm) return true;
        }
        return false;
    },

    canApplyCheckingFix(issue, suggested, manual, issueId = null) {
        if (this.supportsCoordinateCorrection(issue) && issueId) {
            const selection = this.getCheckingGeoSelection(issueId, issue);
            if (selection.correction_mode === 'coordinates') {
                const { latitude, longitude } = selection.coordinates || {};
                return latitude != null && longitude != null
                    && !Number.isNaN(Number(latitude))
                    && !Number.isNaN(Number(longitude));
            }
            if (issue.check_type === 'geo_mismatch') {
                return selection.selected_fields.length > 0;
            }
        }

        if (this.needsManualNumber(issue) && manual.street_number) {
            if (this.needsStreetChoice(issue) && issueId && !this.getCheckingStreetChoice(issueId)) {
                return false;
            }
            return true;
        }

        if (this.needsManualNumber(issue) && issue.suggested?.street_number) {
            if (this.needsStreetChoice(issue) && issueId && !this.getCheckingStreetChoice(issueId)) {
                return false;
            }
            return true;
        }

        if (this.isAddressIssue(issue) && issue.check_type !== 'geo_mismatch' && issueId) {
            const payload = this.buildAddressApplyPayload(issue, issueId);
            const applicable = { ...payload.suggested, ...payload.manual };
            if (this.needsStreetChoice(issue) && !applicable.street) return false;
            if (Object.keys(applicable).length > 0) return true;
        }

        if (issue.can_apply && Object.keys(suggested).length > 0) {
            if (this.isResolutionIssue(issue)) {
                const hasWidth = manual.resolution_width || suggested.width || suggested.resolution_width;
                const hasHeight = manual.resolution_height || suggested.height || suggested.resolution_height;
                return !!(hasWidth && hasHeight);
            }
            if (this.isDimensionIssue(issue)) {
                const hasWidth = manual.width_cm || suggested.width_cm;
                const hasHeight = manual.height_cm || suggested.height_cm;
                return !!(hasWidth && hasHeight);
            }
            return true;
        }

        if (this.needsManualResolution(issue)) {
            return !!(manual.resolution_width && manual.resolution_height);
        }

        if (this.needsManualDimensions(issue)) {
            return !!(manual.width_cm && manual.height_cm);
        }

        return false;
    },

    getCheckingApplyHint(issue) {
        if (this.supportsCoordinateCorrection(issue)) {
            return 'Selecione ao menos um campo divergente, corrija a geolocalização no mapa, ou preencha os campos sugeridos.';
        }
        if (this.needsManualResolution(issue) && this.needsManualDimensions(issue)) {
            return 'Informe resolução (px) e dimensões (cm), ou aguarde uma sugestão automática.';
        }
        if (this.needsManualResolution(issue)) {
            return 'Informe largura e altura da resolução em pixels (px).';
        }
        if (this.needsManualDimensions(issue)) {
            return 'Informe largura e altura em centímetros (cm).';
        }
        if (this.needsManualNumber(issue)) {
            return 'Informe o número da localidade ou aguarde uma sugestão automática.';
        }
        if (this.needsStreetChoice(issue)) {
            return 'Escolha ou digite o logradouro antes de aplicar a correção.';
        }
        return 'Preencha os campos manuais ou aguarde uma sugestão automática.';
    },

    filterApplicableAddressChanges(issue, changes) {
        const current = issue.current || {};
        const filtered = {};

        Object.entries(changes).forEach(([key, value]) => {
            if (key === '_labels' || key === '_full_address') return;
            if (key === 'street_number' && current.street_number) return;
            if (value == null || value === '') return;
            if (current[key] == null || current[key] === '') {
                filtered[key] = value;
            }
        });

        return filtered;
    },

    getAddressFieldLabel(key) {
        const metricAliases = {
            width: 'Largura (px)',
            height: 'Altura (px)',
        };
        if (metricAliases[key]) return metricAliases[key];

        for (const source of ['planning', 'onsign', 'invian']) {
            const label = this.screenFieldLabels[source]?.[key];
            if (label) return label;
        }
        return this.humanizeFieldName(key);
    },

    renderCheckingConfirmBody(issue, suggested, manual, issueId = null) {
        let changes = { ...suggested, ...manual };
        if (this.supportsCoordinateCorrection(issue) && issueId) {
            const selection = this.getCheckingGeoSelection(issueId, issue);
            if (selection.correction_mode === 'coordinates') {
                changes = {
                    latitude: selection.coordinates?.latitude,
                    longitude: selection.coordinates?.longitude,
                };
            } else if (issue.check_type === 'geo_mismatch') {
                changes = selection.suggested;
            } else {
                const payload = this.buildAddressApplyPayload(issue, issueId);
                changes = { ...payload.suggested, ...payload.manual };
            }
        } else if (this.isAddressIssue(issue)) {
            if (issueId && issue.check_type !== 'geo_mismatch') {
                const payload = this.buildAddressApplyPayload(issue, issueId);
                changes = { ...payload.suggested, ...payload.manual };
            } else {
                changes = this.filterApplicableAddressChanges(issue, changes);
            }
        }

        if (this.needsStreetChoice(issue) && issueId) {
            const street = this.getCheckingStreetChoice(issueId);
            if (street) {
                changes = { ...changes, street };
            }
        }
        const labels = { ...(issue.suggested?._labels || {}), ...(issue.current?._labels || {}) };

        const rows = Object.entries(changes).map(([key, value]) => {
            const fieldLabel = labels[key] || this.getAddressFieldLabel(key);
            return `<li><strong>${this.escapeHtml(fieldLabel)}:</strong> ${this.escapeHtml(String(value))}</li>`;
        }).join('');

        return `
            <p>Deseja aplicar a correção abaixo?</p>
            <div class="confirm-summary">
                <p><strong>${this.escapeHtml(issue.screen_label)}</strong>
                <span class="tag tag-${issue.source}">${issue.source.toUpperCase()}</span></p>
                <p class="confirm-context">${this.escapeHtml(issue.title)}</p>
                ${rows ? `<ul class="confirm-changes">${rows}</ul>` : '<p class="confirm-empty">Os dados serão atualizados conforme a sugestão do checking.</p>'}
            </div>
        `;
    },

    confirmModal({ title, body, confirmLabel = 'Confirmar', cancelLabel = 'Cancelar', confirmClass = 'btn-primary' }) {
        return new Promise((resolve) => {
            this.showModal(title, body, [
                {
                    label: cancelLabel,
                    class: 'btn-secondary',
                    action: () => {
                        this.closeModal();
                        resolve(false);
                    },
                },
                {
                    label: confirmLabel,
                    class: confirmClass,
                    action: () => {
                        this.closeModal();
                        resolve(true);
                    },
                },
            ]);
        });
    },

    bindSearch() {
        document.getElementById('btn-search').addEventListener('click', () => this.doSearch());
        document.getElementById('search-input').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') this.doSearch();
        });
        document.getElementById('search-source').addEventListener('change', () => {
            this.loadSearchNetworks();
            const q = document.getElementById('search-input').value.trim();
            if (q.length >= 2) this.doSearch();
        });
        document.getElementById('search-network').addEventListener('change', () => {
            const q = document.getElementById('search-input').value.trim();
            if (q.length >= 2) this.doSearch();
        });
    },

    async loadSearchNetworks() {
        if (!AuthUI.user) return;
        const source = document.getElementById('search-source').value;
        const select = document.getElementById('search-network');
        let current = select.value;

        const data = await this.fetch(
            `/search/networks?source=${encodeURIComponent(source)}`,
            {},
            { skipLoading: true }
        );
        const networks = data.networks || [];

        if (current && !networks.includes(current)) {
            current = '';
        }

        select.innerHTML = '<option value="">Todas as redes</option>' +
            networks.map(n => `<option value="${this.escapeHtml(n)}"${n === current ? ' selected' : ''}>${this.escapeHtml(n)}</option>`).join('');
    },

    async doSearch() {
        if (this.isLoading) return;

        const q = document.getElementById('search-input').value.trim();
        const source = document.getElementById('search-source').value;
        const network = document.getElementById('search-network').value;
        if (q.length < 2) return;

        const params = new URLSearchParams({ q, source });
        if (network) params.set('network', network);

        const data = await this.fetch(`/search?${params.toString()}`);
        const container = document.getElementById('search-results');
        let html = '';

        for (const [sys, results] of Object.entries(data.results || {})) {
            if (!results?.length) continue;
            html += `<div class="card"><h3><span class="tag tag-${sys}">${sys.toUpperCase()}</span> ${results.length} resultados</h3>
                <table class="data-table"><thead><tr>
                    <th>Identificador</th><th>Nome/Local</th><th>Planning Vinculado</th><th>Rede</th><th>Ações</th>
                </tr></thead><tbody>${results.map(r => `<tr>
                    <td>${this.escapeHtml(r.planning_code || r.player_name || r.player_id || r.unit_code)}</td>
                    <td>${this.escapeHtml(r.display_name || r.venue_name || r.unit_code || '-')}</td>
                    <td>${r.planning_code || r.planning_name ? this.escapeHtml(r.planning_code || r.planning_name) : '<span style="color:var(--text-muted)">-</span>'}</td>
                    <td>${this.escapeHtml(r.network || '-')}</td>
                    <td class="action-cell">${this.actionIcon('view', 'Visualizar registro', `App.showScreenDetail('${sys}', ${r.id})`)}</td>
                </tr>`).join('')}</tbody></table></div>`;
        }

        container.innerHTML = html || '<div class="card empty-state">Nenhum resultado encontrado</div>';
    },

    bindRules() {
        document.getElementById('rule-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            if (this.isLoading) return;
            const form = e.target;
            const data = Object.fromEntries(new FormData(form));
            await this.fetch('/rules', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data),
            });
            this.toast('Regra criada!', 'success');
            form.reset();
            this.loadRules();
        });

        document.getElementById('btn-test-rule').addEventListener('click', async () => {
            if (this.isLoading) return;
            const form = document.getElementById('rule-form');
            const data = Object.fromEntries(new FormData(form));
            if (!data.formula) return;

            const result = await this.fetch('/rules/test', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data),
            });

            const el = document.getElementById('rule-test-results');
            el.innerHTML = `<h4 style="margin-top:16px">Resultados do Teste</h4>
                <table class="data-table"><thead><tr><th>Entrada</th><th>Resultado</th></tr></thead>
                <tbody>${(result.results || []).map(r => `<tr>
                    <td>${JSON.stringify(Object.values(r.input).slice(0, 2)).slice(0, 80)}</td>
                    <td><strong>${r.output || '<span style="color:var(--danger)">null</span>'}</strong></td>
                </tr>`).join('')}</tbody></table>`;
        });
    },

    async loadRules() {
        const data = await this.fetch('/rules');
        const container = document.getElementById('rules-list');

        if (!data.rules?.length) {
            container.innerHTML = '<div class="empty-state">Nenhuma regra cadastrada</div>';
            return;
        }

        container.innerHTML = `<table class="data-table"><thead><tr>
            <th>Nome</th><th>Sistema</th><th>Fórmula</th><th>Sucesso/Falha</th><th></th>
        </tr></thead><tbody>${data.rules.filter(r => r.is_active).map(r => `<tr>
            <td>${r.name}</td>
            <td><span class="tag tag-${r.source_system}">${r.source_system}</span></td>
            <td><code>${r.formula}</code></td>
            <td>${r.success_count}/${r.fail_count}</td>
            <td class="action-cell">${this.actionIcon('delete', 'Remover regra', `App.deleteRule(${r.id})`, 'danger')}</td>
        </tr>`).join('')}</tbody></table>`;
    },

    async deleteRule(id) {
        await this.fetch(`/rules/${id}`, { method: 'DELETE' });
        this.toast('Regra removida', 'info');
        this.loadRules();
    },

    bindExport() {
        document.querySelectorAll('.btn-export').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (this.isLoading) return;
                const ssp = btn.closest('.ssp-card').dataset.ssp;
                try {
                    const data = await this.fetch('/export', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ ssp }),
                    });
                    this.toast(`${data.total_rows} registros exportados!`, 'success');
                    if (data.download_url) {
                        window.open('/' + data.download_url, '_blank');
                    }
                    this.loadExportHistory();
                } catch (err) {
                    // toast já exibido
                }
            });
        });
    },

    async loadExportHistory() {
        const data = await this.fetch('/export/history');
        const container = document.getElementById('export-history');

        if (!data.exports?.length) {
            container.innerHTML = '<div class="empty-state">Nenhuma exportação realizada</div>';
            return;
        }

        container.innerHTML = `<table class="data-table"><thead><tr>
            <th>SSP</th><th>Arquivo</th><th>Registros</th><th>Data</th><th></th>
        </tr></thead><tbody>${data.exports.map(e => `<tr>
            <td><span class="tag tag-planning">${e.ssp_name}</span></td>
            <td>${e.filename}</td>
            <td>${e.total_rows}</td>
            <td>${this.formatDate(e.exported_at)}</td>
            <td class="action-cell"><a href="/storage/exports/${e.filename}" class="btn btn-sm btn-icon btn-secondary" title="Download" aria-label="Download" download>${this.icon('download')}</a></td>
        </tr>`).join('')}</tbody></table>`;
    },

    showModal(title, body, buttons = [], options = {}) {
        const modal = document.getElementById('modal');
        modal.classList.toggle('modal-wide', !!options.wide);
        modal.classList.toggle('modal-map', !!options.mapModal);

        document.getElementById('modal-title').textContent = title;
        document.getElementById('modal-body').innerHTML = body;
        document.getElementById('modal-footer').innerHTML = buttons.map((b, i) =>
            `<button class="btn ${b.class}" id="modal-btn-${i}">${b.label}</button>`
        ).join('');
        buttons.forEach((b, i) => {
            document.getElementById(`modal-btn-${i}`).addEventListener('click', async () => {
                if (this.isLoading) return;
                await b.action();
            });
        });
        document.getElementById('modal-overlay').classList.add('active');
    },

    closeModal() {
        if (this.isLoading) return;
        this.destroyGeoMapPicker();
        document.getElementById('modal-overlay').classList.remove('active');
        document.getElementById('modal').classList.remove('modal-wide', 'modal-map');
    },

    bindUsers() {
        if (document.body.dataset.usersBound) return;
        document.body.dataset.usersBound = '1';
        document.getElementById('btn-create-user')?.addEventListener('click', () => this.showCreateUserModal());
        document.getElementById('users-table')?.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-user-action]');
            if (!btn) return;
            const userId = Number(btn.dataset.userId);
            const action = btn.dataset.userAction;
            if (action === 'reset') this.resetUserPassword(userId);
            if (action === 'edit') this.showEditUserModal(userId);
        });
    },

    bindSecurity() {
        if (document.body.dataset.securityBound) return;
        document.body.dataset.securityBound = '1';
        document.getElementById('security-change-password-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            this.submitChangePassword();
        });
        document.getElementById('btn-setup-totp')?.addEventListener('click', () => this.setupTotp());
        document.getElementById('btn-disable-totp')?.addEventListener('click', () => this.disableTotp());
        document.getElementById('security-2fa-method-form')?.addEventListener('submit', (e) => {
            e.preventDefault();
            this.submitTwoFactorMethod();
        });
    },

    async loadUsers() {
        if (AuthUI.user?.role !== 'admin') return;
        const data = await this.fetch('/users');
        const tbody = document.getElementById('users-table-body');
        if (!tbody) return;

        tbody.innerHTML = (data.users || []).map(user => `
            <tr>
                <td>${this.escapeHtml(user.username)}</td>
                <td>${this.escapeHtml(user.email || '—')}</td>
                <td>${this.escapeHtml(user.phone || '—')}</td>
                <td><span class="tag">${user.role === 'admin' ? 'Admin' : 'Usuário'}</span></td>
                <td>${user.is_active ? 'Ativo' : 'Inativo'}</td>
                <td>${user.totp_enabled ? 'Sim' : 'Não'}</td>
                <td class="action-group">
                    <button type="button" class="btn btn-sm btn-secondary" data-user-action="edit" data-user-id="${user.id}">Editar</button>
                    <button type="button" class="btn btn-sm btn-secondary" data-user-action="reset" data-user-id="${user.id}">Reset senha</button>
                </td>
            </tr>
        `).join('') || '<tr><td colspan="7">Nenhum usuário cadastrado.</td></tr>';
    },

    showCreateUserModal() {
        this.showModal('Novo usuário', `
            <form id="create-user-form" class="form-grid">
                <div class="form-group"><label>Usuário</label><input name="username" required></div>
                <div class="form-group"><label>E-mail</label><input name="email" type="email"></div>
                <div class="form-group"><label>Telefone</label><input name="phone" placeholder="5511999999999"></div>
                <div class="form-group"><label>Perfil</label><select name="role"><option value="user">Usuário</option><option value="admin">Administrador</option></select></div>
                <div class="form-group"><label>Enviar senha por</label><select name="notify_channel"><option value="email">E-mail</option><option value="sms">SMS</option><option value="whatsapp">WhatsApp</option></select></div>
            </form>
        `, [
            { label: 'Cancelar', class: 'btn-secondary', action: () => this.closeModal() },
            { label: 'Criar', class: 'btn-primary', action: async () => {
                const form = document.getElementById('create-user-form');
                const payload = Object.fromEntries(new FormData(form));
                await this.fetch('/users', { method: 'POST', body: JSON.stringify(payload) });
                this.closeModal();
                this.toast('Usuário criado.', 'success');
                this.loadUsers();
            }},
        ]);
    },

    async showEditUserModal(userId) {
        const data = await this.fetch('/users');
        const user = (data.users || []).find(item => item.id === userId);
        if (!user) return;

        this.showModal('Editar usuário', `
            <form id="edit-user-form" class="form-grid">
                <div class="form-group"><label>Usuário</label><input value="${this.escapeHtml(user.username)}" disabled></div>
                <div class="form-group"><label>E-mail</label><input name="email" type="email" value="${this.escapeHtml(user.email || '')}"></div>
                <div class="form-group"><label>Telefone</label><input name="phone" value="${this.escapeHtml(user.phone || '')}"></div>
                <div class="form-group"><label>Perfil</label><select name="role"><option value="user"${user.role === 'user' ? ' selected' : ''}>Usuário</option><option value="admin"${user.role === 'admin' ? ' selected' : ''}>Administrador</option></select></div>
                <div class="form-group"><label>Status</label><select name="is_active"><option value="1"${user.is_active ? ' selected' : ''}>Ativo</option><option value="0"${!user.is_active ? ' selected' : ''}>Inativo</option></select></div>
            </form>
        `, [
            { label: 'Cancelar', class: 'btn-secondary', action: () => this.closeModal() },
            { label: 'Salvar', class: 'btn-primary', action: async () => {
                const form = document.getElementById('edit-user-form');
                const payload = Object.fromEntries(new FormData(form));
                payload.is_active = payload.is_active === '1';
                await this.fetch(`/users/${userId}`, { method: 'PUT', body: JSON.stringify(payload) });
                this.closeModal();
                this.toast('Usuário atualizado.', 'success');
                this.loadUsers();
            }},
        ]);
    },

    async resetUserPassword(userId) {
        const channel = await this.promptChannel('Canal para envio da nova senha');
        if (!channel) return;
        await this.fetch(`/users/${userId}/reset-password`, {
            method: 'POST',
            body: JSON.stringify({ channel }),
        });
        this.toast('Nova senha enviada ao usuário.', 'success');
    },

    async promptChannel(title) {
        return new Promise(resolve => {
            this.showModal(title, `
                <div class="form-group">
                    <label>Canal</label>
                    <select id="prompt-channel"><option value="email">E-mail</option><option value="sms">SMS</option><option value="whatsapp">WhatsApp</option></select>
                </div>
            `, [
                { label: 'Cancelar', class: 'btn-secondary', action: () => { this.closeModal(); resolve(null); } },
                { label: 'Confirmar', class: 'btn-primary', action: () => {
                    const value = document.getElementById('prompt-channel')?.value || 'email';
                    this.closeModal();
                    resolve(value);
                }},
            ]);
        });
    },

    async loadSecurity() {
        const user = AuthUI.user;
        if (!user) return;

        const status = document.getElementById('security-2fa-status');
        if (status) {
            status.textContent = user.totp_enabled
                ? 'Autenticador ativo'
                : `Método atual: ${user.two_factor_method || 'none'}`;
        }

        const methodSelect = document.getElementById('security-2fa-method');
        if (methodSelect) {
            methodSelect.value = user.two_factor_method || 'none';
        }

        document.getElementById('security-totp-setup')?.classList.toggle('hidden', user.totp_enabled);
        document.getElementById('security-totp-enabled')?.classList.toggle('hidden', !user.totp_enabled);

        this.syncAutofillUsername();
    },

    renderTotpQrDataUrl(provisioningUri) {
        return new Promise((resolve, reject) => {
            if (typeof QRCode === 'undefined') {
                reject(new Error('Biblioteca de QR Code não carregada.'));
                return;
            }

            QRCode.toDataURL(provisioningUri, {
                width: 256,
                margin: 2,
                errorCorrectionLevel: 'M',
                color: {
                    dark: '#111111',
                    light: '#ffffff',
                },
            }, (error, url) => {
                if (error) {
                    reject(error);
                    return;
                }
                resolve(url);
            });
        });
    },

    async showTotpSetupModal(setupData) {
        this.showModal('Conectar autenticador', `
            <div class="totp-modal">
                <div class="totp-qr-wrap">
                    <img id="security-totp-qr-img" alt="QR Code do autenticador" width="256" height="256">
                </div>
                <p class="form-hint totp-modal-hint">
                    Escaneie o QR Code com o <strong>Google Authenticator</strong> ou <strong>Microsoft Authenticator</strong>.
                </p>
                <details class="totp-manual-details">
                    <summary>Não consegue escanear? Use a chave manual</summary>
                    <code class="totp-secret-code">${this.escapeHtml(setupData.secret)}</code>
                </details>
                <div class="form-group">
                    <label for="modal-totp-code">Código do autenticador</label>
                    <input
                        type="text"
                        id="modal-totp-code"
                        maxlength="8"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        placeholder="000000"
                    >
                </div>
            </div>
        `, [
            { label: 'Cancelar', class: 'btn-secondary', action: () => this.closeModal() },
            { label: 'Confirmar', class: 'btn-primary', action: async () => {
                const code = document.getElementById('modal-totp-code')?.value.trim() || '';
                if (!code) {
                    this.toast('Informe o código do autenticador.', 'error');
                    return;
                }
                await this.fetch('/auth/2fa/confirm', {
                    method: 'POST',
                    body: JSON.stringify({ code }),
                });
                this.closeModal();
                AuthUI.user.totp_enabled = true;
                AuthUI.user.two_factor_method = 'totp';
                this.toast('Autenticador configurado.', 'success');
                this.loadSecurity();
            }},
        ]);

        const img = document.getElementById('security-totp-qr-img');
        if (!img) return;

        img.alt = 'Gerando QR Code...';
        try {
            if (setupData.qr_data_url) {
                img.src = setupData.qr_data_url;
            } else {
                const dataUrl = await this.renderTotpQrDataUrl(setupData.provisioning_uri);
                img.src = dataUrl;
            }
            img.alt = 'QR Code do autenticador';
            document.getElementById('modal-totp-code')?.focus();
        } catch (err) {
            img.remove();
            this.toast(err.message || 'Não foi possível gerar o QR Code. Use a chave manual.', 'error');
        }
    },

    async setupTotp() {
        const data = await this.fetch('/auth/2fa/setup', { method: 'POST', body: '{}' });
        await this.showTotpSetupModal(data);
    },

    async submitChangePassword() {
        const current = document.getElementById('security-current-password')?.value || '';
        const next = document.getElementById('security-new-password')?.value || '';
        const confirm = document.getElementById('security-confirm-password')?.value || '';
        if (next !== confirm) {
            this.toast('A confirmação não confere.', 'error');
            return;
        }
        await this.fetch('/auth/change-password', {
            method: 'POST',
            body: JSON.stringify({ current_password: current, new_password: next }),
        });
        this.toast('Senha alterada.', 'success');
        document.getElementById('security-change-password-form')?.reset();
        AuthUI.user.must_change_password = false;
    },

    async disableTotp() {
        const password = prompt('Confirme sua senha atual:');
        if (!password) return;
        await this.fetch('/auth/2fa/disable', { method: 'POST', body: JSON.stringify({ current_password: password }) });
        AuthUI.user.totp_enabled = false;
        AuthUI.user.two_factor_method = 'none';
        this.toast('Autenticador removido.', 'success');
        this.loadSecurity();
    },

    async submitTwoFactorMethod() {
        const method = document.getElementById('security-2fa-method')?.value || 'none';
        const password = document.getElementById('security-2fa-password')?.value || '';
        await this.fetch('/auth/2fa/method', {
            method: 'POST',
            body: JSON.stringify({ method, current_password: password }),
        });
        AuthUI.user.two_factor_method = method;
        this.toast('Método de verificação atualizado.', 'success');
        this.loadSecurity();
    },

    formatDate(dateStr) {
        if (!dateStr) return '-';
        const d = new Date(dateStr);
        return d.toLocaleDateString('pt-BR') + ' ' + d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
    },
};

document.getElementById('modal-close').addEventListener('click', () => App.closeModal());
document.getElementById('modal-overlay').addEventListener('click', (e) => {
    if (e.target === e.currentTarget && !App.isLoading) App.closeModal();
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !App.isLoading) {
        App.closeModal();
    }
});

document.addEventListener('DOMContentLoaded', () => App.init());
