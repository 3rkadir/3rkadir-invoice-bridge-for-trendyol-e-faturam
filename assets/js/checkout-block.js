/* TY E-Faturam: blok tabanlı ödeme sayfasında Bireysel / Kurumsal anahtarı ve fatura alanları. */
(function () {
    'use strict';

    var cfg = window.tefBlockCheckout || {};
    var wpGlobal = window.wp || {};
    if (!wpGlobal.element) {
        return;
    }

    var el = wpGlobal.element;
    var h = el.createElement;
    var useState = el.useState;
    var NS = 'ty-e-faturam';
    var HOST_ID = 'tef-block-invoice-fields';

    // Bileşen yeniden bağlansa bile seçimler korunur.
    var state = { type: '', number: '', office: '' };

    function push() {
        try {
            var data = wpGlobal.data;
            if (!data) { return; }
            var store = data.dispatch('wc/store/checkout');
            if (!store) { return; }
            var fn = store.setExtensionData || store.__internalSetExtensionData;
            if (typeof fn !== 'function') { return; }
            fn(NS, {
                customer_type: state.type,
                tax_number: state.number,
                tax_office: state.type === 'corporate' ? state.office : ''
            }, true);
        } catch (e) { /* ödeme sayfası bozulmasın */ }
    }

    function digits(value) {
        return String(value || '').replace(/\D/g, '').slice(0, 11);
    }

    function TextField(props) {
        var focus = useState(false);
        var active = focus[0] || props.value !== '';
        return h('div', { className: 'wc-block-components-text-input tef-block-field' + (active ? ' is-active' : '') },
            h('input', {
                type: 'text',
                id: props.id,
                value: props.value,
                placeholder: '',
                maxLength: props.maxLength || undefined,
                inputMode: props.numeric ? 'numeric' : undefined,
                autoComplete: 'off',
                onFocus: function () { focus[1](true); },
                onBlur: function () { focus[1](false); },
                onChange: function (e) { props.onChange(e.target.value); }
            }),
            h('label', { htmlFor: props.id }, props.label)
        );
    }

    function App() {
        var s = useState({ type: state.type, number: state.number, office: state.office });
        var view = s[0];

        function update(next) {
            state = { type: next.type, number: next.number, office: next.office };
            s[1](state);
            push();
        }

        function setType(type) {
            var number = view.number;
            if (type === 'individual' && number === '') {
                number = cfg.defaultTckn || '';
            } else if (type === 'corporate' && number === (cfg.defaultTckn || '') && number !== '') {
                number = '';
            }
            update({ type: type, number: number, office: view.office });
        }

        var toggleOptions = [
            { value: 'individual', label: cfg.individualOption },
            { value: 'corporate', label: cfg.corporateOption }
        ];

        var inputs = toggleOptions.map(function (o) {
            return h('input', {
                key: 'i-' + o.value,
                type: 'radio',
                className: 'tef-toggle__input',
                name: 'tef_block_customer_type',
                id: 'tef_block_type_' + o.value,
                value: o.value,
                checked: view.type === o.value,
                onChange: function () { setType(o.value); }
            });
        });
        var labels = toggleOptions.map(function (o) {
            return h('label', {
                key: 'l-' + o.value,
                className: 'tef-toggle__option',
                htmlFor: 'tef_block_type_' + o.value
            }, o.label);
        });

        var children = [
            h('h2', { key: 'title', className: 'wc-block-components-title tef-block-title' }, cfg.title),
            h('div', { key: 'toggle', className: 'tef-toggle-row' },
                h('span', { className: 'tef-toggle-title' }, cfg.typeLabel),
                h('span', { className: 'tef-toggle', role: 'radiogroup', 'aria-label': cfg.typeLabel },
                    inputs.concat([h('span', { key: 'thumb', className: 'tef-toggle__thumb', 'aria-hidden': 'true' })], labels)
                )
            )
        ];

        if (view.type === 'individual' || view.type === 'corporate') {
            var corporate = view.type === 'corporate';
            children.push(h(TextField, {
                key: 'number-' + view.type,
                id: 'tef_block_tax_number',
                label: corporate ? cfg.corporateLabel : cfg.individualLabel,
                value: view.number,
                maxLength: 11,
                numeric: true,
                onChange: function (v) { update({ type: view.type, number: digits(v), office: view.office }); }
            }));
        }
        if (view.type === 'corporate') {
            children.push(h(TextField, {
                key: 'office',
                id: 'tef_block_tax_office',
                label: cfg.officeLabel,
                value: view.office,
                onChange: function (v) { update({ type: view.type, number: view.number, office: v }); }
            }));
        }

        return h('div', { className: 'tef-invoice-fields tef-invoice-fields--block' }, children);
    }

    var root = null;
    var rootHost = null;

    function findAnchor() {
        var selectors = [
            '.wp-block-woocommerce-checkout-order-note-block',
            '.wp-block-woocommerce-checkout-payment-block',
            '.wp-block-woocommerce-checkout-actions-block'
        ];
        for (var i = 0; i < selectors.length; i++) {
            var node = document.querySelector(selectors[i]);
            if (node && node.parentNode) { return node; }
        }
        return null;
    }

    function mount() {
        var existing = document.getElementById(HOST_ID);
        if (existing && document.body.contains(existing)) { return; }

        var anchor = findAnchor();
        if (!anchor) { return; }

        var host = document.createElement('div');
        host.id = HOST_ID;
        anchor.parentNode.insertBefore(host, anchor);

        if (root && rootHost && !document.body.contains(rootHost)) {
            try { root.unmount(); } catch (e) { /* yok say */ }
            root = null;
        }
        if (typeof el.createRoot === 'function') {
            root = el.createRoot(host);
            root.render(h(App));
        } else {
            el.render(h(App), host);
        }
        rootHost = host;

        push();
        setTimeout(push, 600);
        setTimeout(push, 2000);
    }

    function start() {
        mount();
        var pending = false;
        new MutationObserver(function () {
            if (pending) { return; }
            pending = true;
            window.requestAnimationFrame(function () {
                pending = false;
                mount();
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
