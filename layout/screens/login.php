<!-- Screen: Login -->
<div id="screen-login" class="screen">
    <div class="login-screen-wrap">
        <div class="login-bg-animated"></div>

        <div class="login-card">
            <div class="login-logo-circle">
                <i class="bi bi-controller"></i>
            </div>
            <h1 class="login-title">Mood On</h1>
            <p class="login-subtitle">Свет, камера, вечеринка! ✨</p>

            <div id="login-loading" class="spinner-border text-light mb-4" role="status" style="display:none;">
            </div>

            <!-- Standard Login (Browser) -->
            <div id="login-methods-standard">
                <button class="btn-premium-tg" onclick="loginViaTelegram()">
                    <i class="bi bi-telegram"></i>
                    <span>Войти через Telegram</span>
                </button>

                <!-- Fallback: Login via Bot -->
                <button class="btn-link-subtle mt-2" onclick="loginViaBot()"
                    style="background:none; border:none; color:rgba(255,255,255,0.82); font-size:14px; cursor:pointer; text-decoration:underline; width:100%; min-height:44px;">
                    Не работает? Войти через бота
                </button>

                <!-- New: Login via QR -->
                <button class="btn-link-subtle mt-2" onclick="startQrLogin()"
                    style="background:none; border:none; color:rgba(255,255,255,0.82); font-size:14px; cursor:pointer; text-decoration:underline; width:100%; min-height:44px;">
                    Войти по QR
                </button>

                <div id="bot-auth-status" class="mt-3 text-white-50" style="display:none; font-size:12px; line-height:1.45;">
                </div>

                <div id="qr-auth-container" class="mt-3 text-center" style="display:none; background: rgba(0,0,0,0.2); border-radius: 12px; padding: 15px;">
                    <div id="qr-code-wrapper" class="mb-3 d-inline-block bg-white p-2 rounded" style="display:none;"></div>
                    <div class="d-flex justify-content-center align-items-center gap-2">
                        <div id="qr-loading" class="spinner-border spinner-border-sm text-white-50" role="status" style="display:none;"></div>
                        <p id="qr-auth-status" class="text-white-50 mb-0" style="font-size:12px; line-height:1.45;"></p>
                    </div>
                    <div id="qr-auth-countdown" class="mt-3 align-items-center justify-content-center gap-2 rounded-pill px-3 py-1" style="display:none; font-size:13px; background: rgba(255, 255, 255, 0.1); border: 1px solid rgba(255, 255, 255, 0.2); color: rgba(255, 255, 255, 0.9);">
                        <i class="bi bi-clock-history"></i>
                        <span id="qr-auth-countdown-text" class="fw-medium"></span>
                    </div>
                    <button id="qr-refresh-btn" class="btn btn-sm btn-outline-light mt-2" style="display:none; margin: 0 auto;" onclick="startQrLogin()">Обновить QR</button>
                </div>
            </div>

            <!-- TMA Login (Hidden by default, shown via JS if initData present) -->
            <div id="login-methods-tma" style="display:none;">
                <button class="btn-premium-tg" onclick="window.Telegram?.WebApp?.close ? window.Telegram.WebApp.close() : window.location.reload()">
                    <i class="bi bi-arrow-repeat"></i>
                    <span>Перезапустить Mini App</span>
                </button>
                <button class="btn-link-subtle mt-2" onclick="window.location.reload()"
                    style="background:none; border:none; color:rgba(255,255,255,0.82); font-size:14px; cursor:pointer; text-decoration:underline; width:100%; min-height:44px;">
                    Попробовать снова
                </button>
                <p class="mt-3 text-white-50" style="font-size: 12px;">Сессия Telegram устарела. Закройте и откройте Mini App заново.</p>
            </div>

            <div id="dev-login-panel" class="mt-3 text-start" style="display:none; background: rgba(0,0,0,0.24); border: 1px solid rgba(255,255,255,0.16); border-radius: 12px; padding: 12px;">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <span class="text-white-50" style="font-size: 12px; font-weight: 600; letter-spacing: .02em; text-transform: uppercase;">QA dev login</span>
                    <span class="text-white-50" style="font-size: 11px;">debug only</span>
                </div>
                <label for="dev-login-secret" class="form-label text-white-50 mb-1" style="font-size: 12px;">QA/dev secret</label>
                <input id="dev-login-secret" type="password" class="form-control mb-2" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="Если требуется endpoint">
                <div class="row g-2">
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-light w-100" data-dev-login-index="1" onclick="handleDevLogin(1)">Dev 1</button>
                    </div>
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-light w-100" data-dev-login-index="2" onclick="handleDevLogin(2)">Dev 2</button>
                    </div>
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-light w-100" data-dev-login-index="3" onclick="handleDevLogin(3)">Dev 3</button>
                    </div>
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-light w-100" data-dev-login-index="4" onclick="handleDevLogin(4)">Dev 4</button>
                    </div>
                </div>
                <div id="dev-login-status" class="mt-2" role="status" aria-live="polite" style="display:none; font-size: 12px; line-height: 1.35;"></div>
            </div>

        </div>
    </div>
</div>
