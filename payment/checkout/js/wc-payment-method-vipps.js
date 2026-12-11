const vippsWidgetSettings = wc.wcSettings.getSetting('vipps_data', null);
if (vippsWidgetSettings) window.registerVippsWidgetPaymentMethod(vippsWidgetSettings);
