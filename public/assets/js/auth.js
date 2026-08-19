const AuthUI = {
    csrfToken: '',
    user: null,
    challengeToken: null,
    twoFactorMethod: null,
    view: 'login',

    async bootstrap() {
        try {
            const data = await this.rawFetch('/auth/me', { skipAuthRedirect: true });
            this.csrfToken = data.csrf_token || '';
            if (data.authenticated && data.user) {
                this.user = data.user;
                this.showApp();
                return true;
            }
        } catch (_) {
            try {
                const csrf = await this.rawFetch('/auth/csrf', { skipAuthRedirect: true });
                this.csrfToken = csrf.csrf_token || '';
            } catch (err) {
                App.toast(err.message || 'Falha ao iniciar autenticação.', 'error');
            }
        }

        this.showGate('login');
        return false;
    },

    async showGate(view = 'login') {
        this.view = view;
        await this.refreshCsrf();
        document.getElementById('auth-gate')?.classList.add('active');
        document.querySelector('.app')?.classList.add('auth-locked');
        this.renderGate();
    },

    async refreshCsrf() {
        try {
            const csrf = await this.rawFetch('/auth/csrf', { skipAuthRedirect: true });
            this.csrfToken = csrf.csrf_token || this.csrfToken;
        } catch (_) {
            // Mantém token atual se a renovação falhar.
        }
    },

    showApp() {
        document.getElementById('auth-gate')?.classList.remove('active');
        document.querySelector('.app')?.classList.remove('auth-locked');
        this.updateShell();
        App.onAuthenticated();
    },

    updateShell() {
        const userEl = document.getElementById('sidebar-user');
        const usersNav = document.getElementById('nav-users');
        const securityNav = document.getElementById('nav-security');
        if (!this.user || !userEl) return;

        userEl.innerHTML = `
            <div class="sidebar-user-name">${App.escapeHtml(this.user.username)}</div>
            <div class="sidebar-user-role">${this.user.role === 'admin' ? 'Administrador' : 'Usuário'}</div>
        `;

        if (usersNav) {
            usersNav.style.display = this.user.role === 'admin' ? '' : 'none';
        }
        if (securityNav) {
            securityNav.style.display = '';
        }
    },

    renderGate() {
        const body = document.getElementById('auth-gate-body');
        if (!body) return;

        if (this.view === 'forgot') {
            body.innerHTML = this.renderForgotForm();
            return;
        }

        if (this.view === '2fa') {
            body.innerHTML = this.renderTwoFactorForm();
            return;
        }

        body.innerHTML = this.renderLoginForm();
    },

    renderLoginForm() {
        return `
            <form id="auth-login-form" class="auth-form">
                <div class="form-group">
                    <label for="auth-username">Usuário</label>
                    <input type="text" id="auth-username" autocomplete="username" required>
                </div>
                <div class="form-group">
                    <label for="auth-password">Senha</label>
                    <input type="password" id="auth-password" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Entrar</button>
                <button type="button" class="btn btn-link" id="auth-forgot-link">Esqueci minha senha</button>
            </form>
        `;
    },

    renderForgotForm() {
        return `
            <form id="auth-forgot-form" class="auth-form">
                <p class="form-hint">Informe usuário, e-mail ou telefone cadastrado. Enviaremos uma nova senha temporária.</p>
                <div class="form-group">
                    <label for="auth-forgot-identifier">Identificador</label>
                    <input type="text" id="auth-forgot-identifier" required>
                </div>
                <div class="form-group">
                    <label for="auth-forgot-channel">Enviar por</label>
                    <select id="auth-forgot-channel">
                        <option value="email">E-mail</option>
                        <option value="sms">SMS</option>
                        <option value="whatsapp">WhatsApp</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Recuperar acesso</button>
                <button type="button" class="btn btn-link" id="auth-back-login">Voltar ao login</button>
            </form>
        `;
    },

    renderTwoFactorForm() {
        const methodLabel = {
            totp: 'Autenticador (Google / Microsoft)',
            sms: 'SMS',
            whatsapp: 'WhatsApp',
            email: 'E-mail',
        }[this.twoFactorMethod] || 'Verificação';

        return `
            <form id="auth-2fa-form" class="auth-form">
                <p class="form-hint">Confirme o login com ${App.escapeHtml(methodLabel)}.</p>
                <div class="form-group">
                    <label for="auth-2fa-code">Código</label>
                    <input type="text" id="auth-2fa-code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Confirmar</button>
                <button type="button" class="btn btn-link" id="auth-back-login">Voltar ao login</button>
            </form>
        `;
    },

    bindGateEvents() {
        const gate = document.getElementById('auth-gate');
        if (!gate || gate.dataset.bound) return;
        gate.dataset.bound = '1';

        gate.addEventListener('submit', async (e) => {
            if (e.target.id === 'auth-login-form') {
                e.preventDefault();
                await this.submitLogin();
            }
            if (e.target.id === 'auth-forgot-form') {
                e.preventDefault();
                await this.submitForgot();
            }
            if (e.target.id === 'auth-2fa-form') {
                e.preventDefault();
                await this.submitTwoFactor();
            }
        });

        gate.addEventListener('click', (e) => {
            if (e.target.id === 'auth-forgot-link') {
                e.preventDefault();
                this.showGate('forgot');
            }
            if (e.target.id === 'auth-back-login') {
                e.preventDefault();
                this.challengeToken = null;
                this.showGate('login');
            }
        });

        document.getElementById('btn-logout')?.addEventListener('click', () => this.logout());
    },

    async submitLogin() {
        const username = document.getElementById('auth-username')?.value.trim();
        const password = document.getElementById('auth-password')?.value || '';

        try {
            await this.refreshCsrf();
            const data = await this.rawFetch('/auth/login', {
                method: 'POST',
                body: JSON.stringify({
                    username,
                    password,
                    csrf_token: this.csrfToken,
                }),
            });

            this.csrfToken = data.csrf_token || this.csrfToken;

            if (data.requires_2fa) {
                this.challengeToken = data.challenge_token;
                this.twoFactorMethod = data.method;
                this.showGate('2fa');
                App.toast('Verificação em dois fatores necessária.', 'info');
                return;
            }

            this.user = data.user;
            const sessionCheck = await this.rawFetch('/auth/me', { skipAuthRedirect: true });
            if (!sessionCheck.authenticated || !sessionCheck.user) {
                throw new Error('Login ok, mas a sessão não persistiu. Limpe os cookies do site e tente novamente.');
            }
            this.user = sessionCheck.user;
            this.csrfToken = sessionCheck.csrf_token || this.csrfToken;
            this.showApp();
            App.toast('Login realizado com sucesso.', 'success');

            if (data.must_change_password) {
                App.toast('Altere sua senha temporária em Segurança.', 'info');
                App.navigate('security');
            }
        } catch (err) {
            App.toast(err.message, 'error');
        }
    },

    async submitForgot() {
        const identifier = document.getElementById('auth-forgot-identifier')?.value.trim();
        const channel = document.getElementById('auth-forgot-channel')?.value || 'email';

        try {
            await this.refreshCsrf();
            const data = await this.rawFetch('/auth/forgot-password', {
                method: 'POST',
                body: JSON.stringify({ identifier, channel, csrf_token: this.csrfToken }),
            });
            App.toast(data.message || 'Solicitação enviada.', 'success');
            this.showGate('login');
        } catch (err) {
            App.toast(err.message, 'error');
        }
    },

    async submitTwoFactor() {
        const code = document.getElementById('auth-2fa-code')?.value.trim() || '';

        try {
            await this.refreshCsrf();
            const data = await this.rawFetch('/auth/verify-2fa', {
                method: 'POST',
                body: JSON.stringify({
                    challenge_token: this.challengeToken,
                    code,
                    method: this.twoFactorMethod,
                    csrf_token: this.csrfToken,
                }),
            });

            this.user = data.user;
            this.challengeToken = null;
            const sessionCheck = await this.rawFetch('/auth/me', { skipAuthRedirect: true });
            if (!sessionCheck.authenticated || !sessionCheck.user) {
                throw new Error('Verificação ok, mas a sessão não persistiu. Limpe os cookies do site e tente novamente.');
            }
            this.user = sessionCheck.user;
            this.csrfToken = sessionCheck.csrf_token || this.csrfToken;
            this.showApp();
            App.toast('Login confirmado.', 'success');
        } catch (err) {
            App.toast(err.message, 'error');
        }
    },

    async logout() {
        try {
            await this.rawFetch('/auth/logout', { method: 'POST', body: '{}' });
        } catch (_) {
            // ignore
        }

        this.user = null;
        this.challengeToken = null;
        const csrf = await this.rawFetch('/auth/csrf', { skipAuthRedirect: true }).catch(() => ({ csrf_token: '' }));
        this.csrfToken = csrf.csrf_token || '';
        this.showGate('login');
        App.toast('Sessão encerrada.', 'info');
    },

    async rawFetch(endpoint, options = {}) {
        const method = (options.method || 'GET').toUpperCase();
        const headers = {
            Accept: 'application/json',
            ...(options.headers || {}),
        };

        if (method !== 'GET' && method !== 'HEAD') {
            headers['Content-Type'] = 'application/json';
            if (this.csrfToken) {
                headers['X-CSRF-Token'] = this.csrfToken;
            }
        }

        const res = await fetch(App.apiUrl(endpoint), {
            method,
            headers,
            body: options.body,
            credentials: 'same-origin',
        });

        const text = await res.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (_) {
            throw new Error(`Resposta inválida (${res.status}).`);
        }

        if (!res.ok || (data.error && data.success === false)) {
            if (res.status === 401 && !options.skipAuthRedirect) {
                this.user = null;
                await this.showGate('login');
            }
            throw new Error(data.error || `Erro ${res.status}`);
        }

        if (data.csrf_token) {
            this.csrfToken = data.csrf_token;
        }

        return data;
    },
};
