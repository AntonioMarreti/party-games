/* js/games/tictactoe/index.js */

window.render_tictactoe = function (res) {
    const wrapper = document.getElementById('game-area');
    if (!res || !res.room || !wrapper) return;

    const state = typeof res.room.game_state === 'string'
        ? JSON.parse(res.room.game_state)
        : res.room.game_state;

    // Bots execute 100% server-side via BotRuntime (host-independent).

    // Prevent redundant re-renders (flickering fix)
    const stateHash = JSON.stringify({
        phase: state.phase,
        turn: state.current_turn,
        board: state.board,
        winner: state.winner,
        playersCount: (res.players || []).length
    });

    if (window._tttLastHash === stateHash) return;
    window._tttLastHash = stateHash;

    // Render UI
    window.renderTicTacToe(wrapper, state, res);
};
