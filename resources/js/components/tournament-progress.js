// Read-only, bounded live progress. No refresh while hidden or after terminal status.
export function mountTournamentProgress(root) {
    const message = root.querySelector('[data-progress-message]')
    const phase = root.querySelector('[data-progress-phase]')
    const count = root.querySelector('[data-progress-count]')
    const bar = root.querySelector('[data-progress-bar]')
    const summary = root.querySelector('[data-progress-summary]')
    let stopped = false
    let busy = false
    let controller = null
    let timer = null

    const stop = () => {
        stopped = true
        if (timer !== null) window.clearInterval(timer)
        controller?.abort()
        document.removeEventListener('visibilitychange', onVisibility)
        window.removeEventListener('pagehide', stop)
    }

    const tick = async () => {
        if (stopped || busy || document.hidden) return
        busy = true
        controller = new AbortController()
        const timeout = window.setTimeout(() => controller?.abort(), 8000)
        try {
            const response = await fetch(root.dataset.tournamentProgress, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json' }, signal: controller.signal,
            })
            if ([401, 403, 404, 429].includes(response.status)) {
                message.textContent = 'Live refresh stopped. Refresh the full report manually.'
                stop()
                return
            }
            if (!response.ok) throw new Error('Progress request failed')
            const { status, progress } = await response.json()
            if (!progress) {
                message.textContent = 'No distributed progress is available.'
                stop()
                return
            }
            phase.textContent = progress.phase
            count.textContent = progress.terminal + '/' + progress.total + ' scheduled steps terminal'
            bar.max = Math.max(1, progress.total)
            bar.value = progress.terminal
            summary.textContent = progress.completed + ' completed · ' + progress.failed + ' failed · ' +
                progress.cancelled + ' cancelled · ' + progress.retries + ' retries · ' + progress.redispatches + ' redispatches'
            if (status !== 'running') {
                message.textContent = 'Run ' + status + '. Refresh the full report to view final rankings and evidence.'
                stop()
            } else {
                message.textContent = 'Live summary updated. Detailed tables refresh with the full page.'
            }
        } catch {
            if (!stopped) message.textContent = 'Live summary temporarily unavailable. Refresh the full report manually.'
        } finally {
            window.clearTimeout(timeout)
            busy = false
            controller = null
        }
    }
    const onVisibility = () => { if (!document.hidden) tick() }
    timer = window.setInterval(tick, 20000)
    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener('pagehide', stop, { once: true })
}
