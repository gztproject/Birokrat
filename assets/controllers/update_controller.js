import { Controller } from '@hotwired/stimulus';

const STEPS = ['requirements', 'fetch', 'preflight', 'checkout', 'composer', 'frontend', 'uploads', 'migrate', 'cache'];

export default class extends Controller {
    static targets = [
        'channelButton',
        'channelWarning',
        'checking',
        'summary',
        'currentVersion',
        'latestVersion',
        'releaseLink',
        'summaryText',
        'discardWarning',
        'targetWarning',
        'prodWarning',
        'error',
        'checkButton',
        'startButton',
        'notesCard',
        'notes',
        'progressCard',
        'progressValue',
        'progressBar',
        'progressLabel',
        'runningNotice',
        'result',
        'log',
        'reloadButton',
        'retryButton',
    ];

    static values = {
        statusUrl: String,
        channelUrl: String,
        runUrl: String,
        token: String,
        checkFailed: String,
        startFailed: String,
        startFailedStatus: String,
        startFailedHint: String,
        startFailedForbidden: String,
        alreadyRunning: String,
        connectionLost: String,
        confirm: String,
        upToDate: String,
        none: String,
        available: String,
        rollingBack: String,
        resultUnchanged: String,
        resultRolledBack: String,
        resultRollbackFailed: String,
        resultMigrations: String,
        resultUploads: String,
    };

    connect() {
        this.running = false;
        this.outcome = 'idle';
        this.canStart = false;
        this.currentStep = null;
        this.installedVersion = '';
        this.onLeave = (event) => {
            if (!this.running) {
                return;
            }
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', this.onLeave);
        this.refresh(false);
    }

    disconnect() {
        window.removeEventListener('beforeunload', this.onLeave);
    }

    check() {
        if (this.running) {
            return;
        }
        this.refresh(true);
    }

    async choose(event) {
        if (this.running) {
            return;
        }

        const channel = event.params.channel;
        this.highlightChannel(channel);
        this.showChecking();

        try {
            const response = await fetch(this.channelUrlValue, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new URLSearchParams({
                    token: this.tokenValue,
                    channel,
                }),
            });

            if (!response.ok) {
                await this.refresh(false);
                this.errorTarget.hidden = false;
                this.errorTarget.textContent = this.checkFailedValue;
                return;
            }
        } catch (error) {
            this.showError(this.checkFailedValue);
            return;
        }

        await this.refresh(true);
    }

    async start() {
        if (this.running || this.startButtonTarget.disabled) {
            return;
        }

        if (this.confirmValue && !window.confirm(this.confirmValue.replaceAll('__VERSION__', this.targetVersion || ''))) {
            return;
        }

        this.running = true;
        this.outcome = 'running';
        this.lock(true);
        this.resetProgress();
        this.progressCardTarget.hidden = false;
        this.reloadButtonTarget.hidden = true;
        this.retryButtonTarget.hidden = true;
        this.logTarget.textContent = '';

        try {
            await this.stream();
            if (this.outcome === 'running') {
                // The response ended without a final event: the web server or
                // PHP worker was restarted mid-update, or the connection dropped.
                this.fail(this.connectionLostValue || this.startFailedValue);
            }
        } catch (error) {
            this.fail(this.outcome === 'running' && this.logTarget.textContent !== ''
                ? (this.connectionLostValue || this.startFailedValue)
                : (error.message || this.startFailedValue));
        } finally {
            this.running = false;
            this.lock(false);
            this.startButtonTarget.disabled = !this.canStart || this.outcome === 'success';
            this.reloadButtonTarget.hidden = this.outcome !== 'success';
            this.retryButtonTarget.hidden = this.outcome !== 'failed';
        }
    }

    retry() {
        this.start();
    }

    reload() {
        window.location.reload();
    }

    async refresh(force) {
        this.showChecking();
        const url = new URL(this.statusUrlValue, window.location.origin);
        if (force) {
            url.searchParams.set('refresh', '1');
        }

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!response.ok) {
                throw new Error(this.checkFailedValue);
            }
            this.render(await response.json());
        } catch (error) {
            this.showError(this.checkFailedValue);
        }
    }

    render(data) {
        this.checkingTarget.hidden = true;
        this.highlightChannel(data.channel);
        this.channelWarningTarget.hidden = data.channel !== 'prerelease';

        if (data.error) {
            this.showError(this.checkFailedValue);
            return;
        }

        this.errorTarget.hidden = true;
        this.summaryTarget.hidden = false;
        this.currentVersionTarget.textContent = data.currentVersion || '';
        this.showLatest(data.latestVersion, data.releaseUrl);
        this.notesCardTarget.hidden = !data.notesHtml;
        this.notesTarget.innerHTML = data.notesHtml || '';

        const available = Boolean(data.updateAvailable);
        this.targetVersion = data.latestVersion || '';
        this.canStart = available && Boolean(data.canUpdate);
        this.discardWarningTarget.hidden = !available;
        this.targetWarningTarget.hidden = !(available && data.prerelease);
        this.prodWarningTarget.hidden = !(available && !data.canUpdate);
        this.startButtonTarget.disabled = !this.canStart;

        if (!data.latestVersion) {
            this.summaryTextTarget.textContent = this.noneValue;
        } else if (available) {
            this.summaryTextTarget.textContent = this.availableValue.replaceAll('__VERSION__', data.latestVersion);
        } else {
            this.summaryTextTarget.textContent = this.upToDateValue;
        }
    }

    showLatest(version, url) {
        const label = version || '—';
        const safe = typeof url === 'string' && url.startsWith('https://github.com/gztproject/Birokrat/');

        this.latestVersionTarget.hidden = safe;
        this.latestVersionTarget.textContent = label;
        this.releaseLinkTarget.hidden = !safe;
        if (safe) {
            this.releaseLinkTarget.href = url;
            this.releaseLinkTarget.textContent = label;
        }
    }

    showChecking() {
        this.checkingTarget.hidden = false;
        this.summaryTarget.hidden = true;
        this.errorTarget.hidden = true;
        this.notesCardTarget.hidden = true;
        this.startButtonTarget.disabled = true;
    }

    showError(message) {
        this.checkingTarget.hidden = true;
        this.summaryTarget.hidden = true;
        this.errorTarget.hidden = false;
        this.errorTarget.textContent = message;
        this.canStart = false;
        this.startButtonTarget.disabled = true;
    }

    highlightChannel(channel) {
        this.channelButtonTargets.forEach((button) => {
            const selected = button.dataset.channel === channel;
            button.classList.toggle('btn-primary', selected);
            button.classList.toggle('btn-outline-primary', !selected);
            button.setAttribute('aria-pressed', selected ? 'true' : 'false');
        });
    }

    lock(locked) {
        this.channelButtonTargets.forEach((button) => {
            button.disabled = locked;
        });
        this.checkButtonTarget.disabled = locked;
        if (locked) {
            this.startButtonTarget.disabled = true;
        }
    }

    resetProgress() {
        this.currentStep = null;
        this.element.querySelectorAll('[data-step]').forEach((item) => {
            item.dataset.state = 'pending';
        });
        this.progressBarTarget.classList.add('progress-bar-animated', 'progress-bar-striped');
        this.progressBarTarget.classList.remove('bg-danger', 'bg-success', 'bg-warning');
        this.runningNoticeTarget.hidden = false;
        this.resultTarget.hidden = true;
        this.resultTarget.replaceChildren();
        this.setProgress(0, '');
    }

    setProgress(progress, message) {
        const value = Math.max(0, Math.min(100, Number(progress) || 0));
        const text = `${value}%`;
        this.progressValueTarget.textContent = text;
        this.progressBarTarget.style.width = text;
        this.progressBarTarget.textContent = text;
        this.progressBarTarget.setAttribute('aria-valuenow', String(value));
        this.progressLabelTarget.textContent = message || '';
        this.progressLabelTarget.hidden = !message;
    }

    markStep(step, failed = false) {
        if (step && step !== 'done') {
            this.currentStep = step;
        }

        const index = STEPS.indexOf(step);
        this.element.querySelectorAll('[data-step]').forEach((item) => {
            const itemIndex = STEPS.indexOf(item.dataset.step);
            if (step === 'done') {
                item.dataset.state = 'done';
                return;
            }
            if (failed && item.dataset.step === (step || this.currentStep)) {
                item.dataset.state = 'failed';
                return;
            }
            if (index === -1) {
                return;
            }
            if (itemIndex < index) {
                item.dataset.state = 'done';
            } else if (itemIndex === index) {
                item.dataset.state = failed ? 'failed' : 'current';
            } else {
                item.dataset.state = 'pending';
            }
        });
    }

    appendLog(message) {
        this.logTarget.append(document.createTextNode(`${message}\n`));
        this.logTarget.scrollTop = this.logTarget.scrollHeight;
    }

    fail(message) {
        this.outcome = 'failed';
        this.markStep(this.currentStep, true);
        this.appendLog(message);
        this.showResult(String(message).split('\n'), 'danger');
        this.progressBarTarget.classList.remove('progress-bar-animated', 'bg-warning');
        this.progressBarTarget.classList.add('bg-danger');
        this.runningNoticeTarget.hidden = true;
    }

    // The outcome in words, above the log: one paragraph per line.
    showResult(lines, level) {
        const paragraphs = lines.filter((line) => line && line.trim() !== '').map((line) => {
            const paragraph = document.createElement('p');
            paragraph.textContent = line;
            return paragraph;
        });
        this.resultTarget.replaceChildren(...paragraphs);
        this.resultTarget.classList.remove('alert-danger', 'alert-warning');
        this.resultTarget.classList.add(`alert-${level}`);
        this.resultTarget.hidden = paragraphs.length === 0;
    }

    stepLabel(step) {
        const item = step ? this.element.querySelector(`[data-step="${CSS.escape(step)}"]`) : null;
        return item ? item.textContent.trim() : (step || '');
    }

    // What Update.sh reported about a run that did not install the release.
    // Empty when it reported nothing, as a script from an older release does.
    describeResult(event) {
        const templates = {
            unchanged: this.resultUnchangedValue,
            rolled_back: this.resultRolledBackValue,
            rollback_failed: this.resultRollbackFailedValue,
        };
        const template = templates[event.outcome];
        if (!template) {
            return [];
        }

        const lines = [template
            .replaceAll('__STEP__', this.stepLabel(event.step))
            .replaceAll('__VERSION__', this.installedVersion)];
        const flags = Array.isArray(event.flags) ? event.flags : [];
        if (flags.includes('migrations')) {
            lines.push(this.resultMigrationsValue);
        }
        if (flags.includes('uploads')) {
            lines.push(this.resultUploadsValue);
        }
        if (event.detail) {
            lines.push(event.detail);
        }

        return lines;
    }

    // POST /admin/update answered with an error instead of a stream.
    startError(status) {
        const lines = [(this.startFailedStatusValue || this.startFailedValue).replaceAll('__STATUS__', String(status))];
        if (status >= 500) {
            lines.push(this.startFailedHintValue);
        } else if (status === 401 || status === 403) {
            lines.push(this.startFailedForbiddenValue);
        }

        return lines.filter(Boolean).join('\n');
    }

    handleEvent(event) {
        switch (event.type) {
        case 'meta':
            this.installedVersion = event.currentVersion || '';
            this.appendLog(`Updating from ${event.currentVersion} to ${event.targetVersion}.`);
            break;
        case 'progress':
            if (event.step === 'rollback') {
                // A step failed and the script is restoring the previous
                // release: keep that step marked, the bar turns to a warning.
                this.markStep(this.currentStep, true);
                this.progressBarTarget.classList.add('bg-warning');
                this.setProgress(event.progress, this.rollingBackValue || event.message);
                this.appendLog(event.message);
                break;
            }
            this.markStep(event.step);
            this.setProgress(event.progress, event.message);
            break;
        case 'output':
            this.appendLog(event.channel === 'stderr' ? `[stderr] ${event.message}` : event.message);
            break;
        case 'complete':
            this.outcome = 'success';
            this.markStep('done');
            this.setProgress(100, event.message);
            this.progressBarTarget.classList.remove('progress-bar-animated');
            this.progressBarTarget.classList.add('bg-success');
            this.runningNoticeTarget.hidden = true;
            break;
        case 'failed': {
            const lines = this.describeResult(event);
            if (event.step) {
                this.currentStep = event.step;
            }
            this.fail(event.message || this.startFailedValue);
            // The words are in the result box; the line under the bar would
            // only repeat them.
            this.setProgress(event.progress, '');
            if (lines.length > 0) {
                // The server still runs a whole release unless the rollback
                // itself failed.
                this.showResult(lines, event.outcome === 'rollback_failed' ? 'danger' : 'warning');
            }
            break;
        }
        default:
            this.appendLog(JSON.stringify(event));
            break;
        }
    }

    async stream() {
        const response = await fetch(this.runUrlValue, {
            method: 'POST',
            headers: {
                Accept: 'application/x-ndjson',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: new URLSearchParams({ token: this.tokenValue }),
        });

        if (response.status === 409) {
            throw new Error(this.alreadyRunningValue || this.startFailedValue);
        }

        if (!response.ok) {
            throw new Error(this.startError(response.status));
        }

        if (response.redirected || !(response.headers.get('Content-Type') || '').includes('ndjson')) {
            // Not the update stream: most likely the login page after the
            // session ended.
            throw new Error([this.startFailedValue, this.startFailedForbiddenValue].filter(Boolean).join('\n'));
        }

        if (!response.body || typeof response.body.getReader !== 'function') {
            this.consumeLines(await response.text());
            return;
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        while (true) {
            const { done, value } = await reader.read();
            buffer += decoder.decode(value || new Uint8Array(), { stream: !done });
            const lines = buffer.split('\n');
            buffer = lines.pop() || '';
            this.consumeLines(lines.join('\n'));
            if (done) {
                break;
            }
        }

        if (buffer.trim() !== '') {
            this.consumeLines(buffer);
        }
    }

    consumeLines(chunk) {
        chunk.split('\n').filter((line) => line.trim() !== '').forEach((line) => {
            try {
                this.handleEvent(JSON.parse(line));
            } catch (error) {
                this.appendLog(line);
            }
        });
    }
}
