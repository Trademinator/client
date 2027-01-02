'use strict';

// Presentation rules only. Trade validity is decided independently by the daemon.
window.ResourceView = (() => {
    const translated = (key, fallback) => typeof messages !== 'undefined' && messages['ops.'+key] || fallback;
    function interval(m) {
        let period = Number(m.period_ms);
        if (!(period > 0)) {
            const match = /^(\d+)([smhdw])$/.exec(m.period || '');
            if (!match) return null;
            period = Number(match[1])*({s:1000,m:60000,h:3600000,d:86400000,w:604800000})[match[2]];
        }
        return period>0 && Number.isFinite(period) ? Math.max(1000,period/120) : null;
    }
    function freshness(m,now=Date.now()) {
        if (m.disconnected || m.connected===false || ['offline','disconnected'].includes(m.state)) return 'Disconnected';
        if (['stopped','stopping'].includes(String(m.state).toLowerCase())) return '';
        const at = Number(m.observed_at_ms ?? m.at);
        if (!Number.isFinite(at) || at<=0 || at>now+30000 || m.current===null) return 'Unavailable';
        const due = Number(m.observation_due), sampled = Number(m.sampled_at_ms);
        // A planned observation is not late just because an older continuous-polling
        // threshold elapsed. A stopped worker's cached deadline cannot hide a stale sample.
        if (Number.isFinite(due) && due>at && Number.isFinite(sampled) && sampled>=at && sampled<=now+30000) {
            if (now-sampled>15000) return 'Stale snapshot';
            return now>due+30000 ? translated('observation_overdue','Price check overdue') : '';
        }
        const every = interval(m);
        if (!every) return 'Unavailable';
        if (now-at > 5*every) return 'Stale';
        if (now-at > 2*every) return 'Delayed';
        return '';
    }
    function failure(m) {
        const error=m.inference_error;
        if (!error) return '';
        const reason=error.reason ? translated(error.reason,error.reason.replaceAll('_', ' ')) :
            translated('intelligence_unavailable','Intelligence unavailable');
        return reason+(Number.isInteger(error.http_status) ? ' (HTTP '+error.http_status+')' : '');
    }
    function marketWarning(m) {
        return m.warning==='knn_abstention' ? null : m.warning;
    }
    function marketState(m,now=Date.now()) {
        if (m.disconnected || m.connected===false || ['offline','disconnected'].includes(m.state)) return 'Disconnected';
        const state=String(m.state).toLowerCase();
        if (state==='stopped') return translated('stopped','Stopped');
        if (state==='stopping') return translated('stopping','Stopping');
        if (state==='failed' && m.worker_failure) return translated(m.worker_failure,'Paper worker failed');
        const reason=failure(m);
        if (m.state==='paused') return translated('paused','Market paused')+(reason ? ' · '+reason : '');
        return reason || marketWarning(m) || freshness(m,now) ||
            (m.warning==='knn_abstention' ? translated(m.warning,'Hold · KNN abstained') : m.state);
    }
    function render(container,snapshot) {
        const state = snapshot?.resources;
        if (!state) return;
        const paused = state.level==='suspended';
        const warning = paused || state.level==='reduced';
        const panel = document.createElement('div');
        panel.className = paused ? 'alert alert-danger mb-0' : warning ? 'op-alert' : 'op-top';
        if (warning) {
            panel.setAttribute('role','status');
            const heading = document.createElement('strong');
            const summary = document.createElement('div');
            const cause = state.pressure>=2 ? translated('cpu_critical','Very high system CPU usage') :
                state.pressure ? translated('cpu_high','High system CPU usage') :
                state.memory ? translated('memory_low','Low available memory') :
                translated('scheduler_lag','Daemon scheduling delay');
            heading.textContent = cause+' · '+(paused ? translated('tasks_suspended','Background tasks suspended') :
                translated('tasks_reduced','Background tasks reduced'));
            summary.textContent = translated('resource_impact',
                'Calibration, history downloads, reports and exports may take longer. Trading and order monitoring have priority. Background tasks resume automatically.');
            if (state.recover!=null) summary.textContent += ' '+translated('cpu_recovering','Checking for sustained recovery.');
            panel.append(heading,summary);
        }
        const percent = n => ClientView.percent(n,1);
        const details = document.createElement('small');
        details.textContent = [
            translated('system_cpu','System CPU')+' '+percent(state.cpu),
            translated('client_cpu','Client CPU')+' '+percent(state.client_cpu),
            translated('memory_available','Available memory')+' '+percent(state.available),
            translated('background_budget','Background CPU budget')+' '+percent(state.budget),
        ].join(' · ');
        panel.append(details);
        container.append(panel);
    }
    return {render,freshness,interval,failure,marketWarning,marketState};
})();
