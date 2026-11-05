(function () {
    'use strict';
    window.AdminBranding = {
        apply: function (site) {
            if (!site || typeof site !== 'object') return;
            var name = typeof site.admin_app_name === 'string' && site.admin_app_name !== ''
                ? site.admin_app_name : site.app_name || 'V2Board';
            if (window.settings.title === name) return;
            window.settings.title = name;
            document.title = name;
            window.dispatchEvent(new Event('admin-branding-change'));
        }
    };
}());
