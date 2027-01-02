// Only invalidate the PHP projection. No private room data crosses the hub.
window.RoomRealtime = (() => {
    let socket, identity, ticket, timer, handshake;
    let ready = false, idle = false, hasBots = false, mixedClients = false, roomStatus = '';
    let pending = false, running = false;
    let failures = 0, retryAt = 0, lastSync = 0;

    function stop() {
        clearTimeout(timer);
        timer = null;
        clearTimeout(handshake);
        handshake = null;
        const old = socket;
        socket = identity = ticket = null;
        pending = ready = idle = hasBots = mixedClients = false;
        roomStatus = '';
        old?.close();
    }

    function resetBackoff() {
        failures = 0;
        retryAt = 0;
        if (socket && socket.readyState >= 2) {
            stop();
        }
    }

    function isHealthy() {
        return Boolean(ready && socket && socket.readyState === 1);
    }

    function refresh() {
        if (!socket || document.hidden) return;
        pending = true;
        if (running || timer) return;
        timer = setTimeout(async () => {
            timer = null;
            if (!socket || document.hidden) return;
            if (window.__pgSuspendPolling) return refresh();
            running = true;
            pending = false;
            const source = socket;
            try {
                await window.checkState({ realtime: true, valid: () => source === socket });
            } catch {
                // Periodic reconciliation stays active.
            } finally {
                running = false;
                if (pending) refresh();
            }
        }, 120);
    }

    function failed() {
        stop();
        retryAt = Date.now() + Math.min(30000, 1000 * 2 ** failures++) + Math.random()*500;
    }

    function sync(res) {
        if (!res?.ws_ticket || document.hidden || !['https://dev.moodon.top', 'https://moodon.top'].includes(location.origin)
            || !window.WebSocket) return stop();
        const id = res.ws_ticket.split(':').slice(1,3).join(':');
        if (identity !== id) stop();
        const players = Array.isArray(res.players) ? res.players : [];
        hasBots = players.some(p => Number(p?.is_bot || 0) === 1) || Number(res.bot_next_due_ms || 0) > 0;
        mixedClients = Boolean(res.mixed_clients);
        roomStatus = res.room?.status || '';
        idle = !mixedClients && roomStatus === 'waiting';
        lastSync = Date.now();
        ticket = res.ws_ticket;
        if (socket) {
            if (socket.readyState === 1) socket.send(ticket);
            return;
        }
        if (Date.now() < retryAt) return;
        identity = id;
        try {
            const ws = socket = new WebSocket(`wss://${location.host}/realtime`);
            handshake = setTimeout(failed, 5000);
            ws.onopen = () => { if (socket === ws) ws.send(ticket); };
            ws.onclose = () => { if (socket === ws) failed(); };
            ws.onmessage = ({data}) => {
                if (socket !== ws) return;
                if (data === 'ready') {
                    clearTimeout(handshake);
                    ready = true;
                    failures = retryAt = 0;
                    lastSync = Date.now();
                    refresh(); // Close the gap between snapshot and subscription.
                } else if (ready && data === 'changed') refresh();
            };
        } catch { failed(); }
    }

    // In-game polling also advances bots and deadlines.
    function skipPoll() {
        if (!isHealthy()) return false;
        const elapsed = Date.now() - lastSync;
        if (idle) return elapsed < 8000;
        if (roomStatus === 'playing' && !mixedClients && !hasBots) {
            return elapsed < 6000;
        }
        return false;
    }

    return { sync, stop, resetBackoff, wake: resetBackoff, isHealthy, skipPoll };
})();
