( function ( blocksRegistry, settings, element, i18n ) {
    if ( ! blocksRegistry || !settings || !element ) {
        return;
    }

    const { registerPaymentMethod } = blocksRegistry;
    const { createElement } = element;
    const { __ } = i18n || {};
    const config = settings.getSetting( 'paynimbo_data', window.PaynimboBlocksData || {} );

    const title = config.title || __( 'Pay with PayNimbo', 'paynimbo-for-woocommerce' );
    const description = config.description || __( 'You will be redirected to PayNimbo to complete the payment with USDC on Base.', 'paynimbo-for-woocommerce' );

    const Content = () => createElement( 'div', { className: 'paynimbo-blocks-description' }, description );

    registerPaymentMethod( {
        name: 'paynimbo',
        label: createElement( 'span', null, title ),
        ariaLabel: title,
        canMakePayment: () => true,
        content: createElement( Content, null ),
        edit: createElement( Content, null ),
        supports: {
            features: [ 'products' ],
        },
    } );
} )( window.wc && window.wc.wcBlocksRegistry, window.wc && window.wc.wcSettings, window.wp && window.wp.element, window.wp && window.wp.i18n );

