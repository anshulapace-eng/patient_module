(function () {
    function getToastContainer() {
        let container = document.getElementById('appToastContainer');
        if (!container) {
            container = document.createElement('div');
            container.id = 'appToastContainer';
            container.className = 'app-toast-container';
            document.body.appendChild(container);
        }
        return container;
    }

    function startToastTimer(toastEl, duration, redirectUrl) {
        const ms = Number(duration) > 0 ? Number(duration) : 2500;
        toastEl.style.setProperty('--toast-duration', ms + 'ms');

        window.setTimeout(function () {
            toastEl.classList.add('is-hiding');
            window.setTimeout(function () {
                toastEl.remove();
                if (redirectUrl && redirectUrl.trim() !== '') {
                    window.location.href = redirectUrl;
                }
            }, 250);
        }, ms);
    }

    // Global function for JS / AJAX / Validation calls
    window.showAppToast = function (options) {
        const opts = options || {};
        const type = opts.type || 'success'; // 'success' | 'error' | 'warning'
        const message = opts.message || '';
        const redirect = opts.redirect || '';
        const duration = opts.duration || (type === 'error' ? 3500 : 2500);

        const defaultTitles = {
            success: 'Success!',
            error: 'Error!',
            warning: 'Warning!'
        };
        const icons = {
            success: 'fa-check',
            error: 'fa-triangle-exclamation',
            warning: 'fa-circle-exclamation'
        };

        const title = opts.title || defaultTitles[type] || 'Notice';
        const iconClass = icons[type] || 'fa-check';

        const toast = document.createElement('div');
        toast.className = 'app-toast app-toast-' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');

        toast.innerHTML =
            '<span class="app-toast-icon" aria-hidden="true"><i class="fa-solid ' + iconClass + '"></i></span>' +
            '<span class="app-toast-copy">' +
                '<strong class="app-toast-title"></strong>' +
                '<span class="app-toast-message"></span>' +
            '</span>' +
            '<span class="app-toast-progress" aria-hidden="true"></span>';

        toast.querySelector('.app-toast-title').textContent = title;
        toast.querySelector('.app-toast-message').textContent = message;

        getToastContainer().appendChild(toast);
        startToastTimer(toast, duration, redirect);
    };

    // Auto-trigger PHP-rendered toasts on page load
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.app-toast[data-auto-init="true"]').forEach(function (toastEl) {
            const duration = toastEl.dataset.duration || 2500;
            const redirectUrl = toastEl.dataset.redirect || '';
            startToastTimer(toastEl, duration, redirectUrl);
        });
    });
})();