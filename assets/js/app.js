/**
 * VeroBox Rewards — Shared UI/UX & Responsive Navigation Script (Task 18)
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        initMobileSidebar();
        initConfirmations();
        initFormLoadingStates();
    });

    function initMobileSidebar() {
        var wrapper = document.querySelector('.vb-admin-wrapper');
        var desktopSidebar = document.querySelector('aside.vb-sidebar');
        var topbar = document.querySelector('.vb-topbar');

        if (!wrapper || !desktopSidebar || !topbar) {
            return;
        }

        // Only inject if the page doesn't already render a dedicated offcanvas drawer.
        var existingOffcanvas = document.querySelector('.offcanvas.vb-mobile-sidebar');
        if (!existingOffcanvas) {
            var drawerId = 'vbAutoMobileSidebar';
            var offcanvas = document.createElement('div');
            offcanvas.className = 'offcanvas offcanvas-start vb-mobile-sidebar d-lg-none';
            offcanvas.tabIndex = -1;
            offcanvas.id = drawerId;
            offcanvas.setAttribute('aria-labelledby', drawerId + 'Label');

            var header = document.createElement('div');
            header.className = 'offcanvas-header border-bottom border-light border-opacity-10';

            var titleWrap = document.createElement('div');
            titleWrap.className = 'd-flex align-items-center gap-2';
            titleWrap.id = drawerId + 'Label';
            titleWrap.innerHTML = '<span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>'
                + '<span class="fw-bold text-white vb-brand-font">VeroBox Rewards</span>';

            var closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'btn-close btn-close-white';
            closeBtn.setAttribute('data-bs-dismiss', 'offcanvas');
            closeBtn.setAttribute('aria-label', 'Close menu');

            header.appendChild(titleWrap);
            header.appendChild(closeBtn);

            var body = document.createElement('div');
            body.className = 'offcanvas-body d-flex flex-column justify-content-between';

            var nav = desktopSidebar.querySelector('.vb-sidebar-nav');
            if (nav) {
                var navClone = nav.cloneNode(true);
                navClone.classList.add('p-0');
                body.appendChild(navClone);
            }

            var footer = desktopSidebar.querySelector('.vb-sidebar-footer');
            if (footer) {
                var footerClone = footer.cloneNode(true);
                footerClone.classList.remove('vb-sidebar-footer');
                footerClone.classList.add('pt-3', 'border-top', 'border-light', 'border-opacity-10');
                body.appendChild(footerClone);
            }

            offcanvas.appendChild(header);
            offcanvas.appendChild(body);
            wrapper.insertBefore(offcanvas, desktopSidebar.nextSibling);

            var toggleBtn = document.createElement('button');
            toggleBtn.type = 'button';
            toggleBtn.className = 'btn vb-btn-outline btn-sm d-lg-none me-2 flex-shrink-0';
            toggleBtn.setAttribute('data-bs-toggle', 'offcanvas');
            toggleBtn.setAttribute('data-bs-target', '#' + drawerId);
            toggleBtn.setAttribute('aria-controls', drawerId);
            toggleBtn.setAttribute('aria-label', 'Open navigation menu');
            toggleBtn.innerHTML = '<i class="fa-solid fa-bars"></i>';

            var leftGroup = topbar.firstElementChild;
            if (leftGroup) {
                var row = document.createElement('div');
                row.className = 'd-flex align-items-center gap-2';
                topbar.insertBefore(row, leftGroup);
                row.appendChild(toggleBtn);
                row.appendChild(leftGroup);
            }
        }

        // Close mobile offcanvas drawer when clicking an in-page hash anchor.
        document.querySelectorAll('.offcanvas.vb-mobile-sidebar a[href*="#"]').forEach(function (link) {
            link.addEventListener('click', function () {
                var drawer = link.closest('.offcanvas');
                if (drawer && window.bootstrap && window.bootstrap.Offcanvas) {
                    var instance = window.bootstrap.Offcanvas.getInstance(drawer);
                    if (instance) {
                        instance.hide();
                    }
                }
            });
        });
    }

    function initConfirmations() {
        document.querySelectorAll('form[data-confirm]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                var msg = form.getAttribute('data-confirm');
                if (msg && !window.confirm(msg)) {
                    event.preventDefault();
                }
            });
        });
    }

    function initFormLoadingStates() {
        document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented) {
                    return;
                }

                // Do not lock download/CSV export forms because the browser stays on the current page.
                var actionAttr = (form.getAttribute('action') || '').toLowerCase();
                var hiddenAction = form.querySelector('input[name="action"]');
                if (actionAttr.indexOf('export') !== -1 || (hiddenAction && hiddenAction.value === 'export_csv')) {
                    return;
                }

                var submitter = event.submitter || form.querySelector('button[type="submit"]');
                if (!submitter || submitter.disabled) {
                    return;
                }

                if (submitter.name) {
                    var hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = submitter.name;
                    hidden.value = submitter.value;
                    form.appendChild(hidden);
                }

                submitter.disabled = true;
                var label = submitter.textContent ? submitter.textContent.trim() : 'Processing';
                submitter.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + label;
            });
        });
    }
})();
