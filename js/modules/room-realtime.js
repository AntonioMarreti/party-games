// Only invalidate the PHP projection. No private room data crosses the hub.
window.RoomRealtime = (() => {
    let socket, identity, ticket, timer, handshake;
    let ready = false, idle = false, pending = false, running = false;
    let failures = 0, retryAt = 0, lastSync = 0;

    function stop() {
        clearTimeout(timer);
        timer = null;
        clearTimeout(handshake);
        const old = socket;
        socket = identity = ticket = null;
        pending = ready = idle = false;
        old?.close();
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
        if (!res.ws_ticket || document.hidden || !['https://dev.moodon.top', 'https://moodon.top'].includes(location.origin)
            || !window.WebSocket) return stop();
        const id = res.ws_ticket.split(':').slice(1,3).join(':');
        if (identity !== id) stop();
        idle = !res.mixed_clients && res.room.status === 'waiting';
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
                    refresh(); // Close the gap between snapshot and subscription.
                } else if (ready && data === 'changed') refresh();
            };
        } catch { failed(); }
    }

    // In-game polling also advances bots and deadlines.
    return { sync, stop, skipPoll: () => ready && idle && Date.now() - lastSync < 8000 };
})();
