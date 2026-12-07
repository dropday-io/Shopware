import enGB from './snippet/en-GB.json';
import deDE from './snippet/de-DE.json';
import SwFlowDropdaySendOrderModal from './component/sw-flow-dropday-send-order-modal';
import DropdayTestConnectionApiService from './service/dropday-test-connection.api.service';
import DropdayOrderSyncApiService from './service/dropday-order-sync.api.service';
import DropdayWebhookApiService from './service/dropday-webhook.api.service';
import './component/sw-dropday-test-connection';
import './component/sw-dropday-order-sync-card';
import './component/sw-dropday-webhook';
import './component/sw-dropday-shipments-card';
import './extension/sw-order-detail-details';

Shopware.Locale.extend('en-GB', enGB);
Shopware.Locale.extend('de-DE', deDE);

Shopware.Service().register('dropdayTestConnectionApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new DropdayTestConnectionApiService(initContainer.httpClient, container.loginService);
});

Shopware.Service().register('dropdayOrderSyncApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new DropdayOrderSyncApiService(initContainer.httpClient, container.loginService);
});

Shopware.Service().register('dropdayWebhookApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new DropdayWebhookApiService(initContainer.httpClient, container.loginService);
});

// Registered under the name Flow Builder derives from the action name:
// "action.dropday.send.order" -> "sw-flow-dropday-send-order-modal"
// (see sw-flow-sequence-action's getActionModalName()).
Shopware.Component.register('sw-flow-dropday-send-order-modal', SwFlowDropdaySendOrderModal);

// The backend already returns "action.dropday.send.order" from /api/_info/flow-actions.json
// (any flow.action-tagged service is picked up automatically), so it appears in the Flow
// Builder action picker without any admin JS at all - just with a generic "?" icon and an
// "unknown action" label, grouped under "General". This registers the proper label, icon
// and group instead, keyed by flowBuilderService's derived key: strip the "action." prefix
// from the action name and camelCase the remaining dot-separated parts (so
// "action.dropday.send.order" -> "dropdaySendOrder").
const flowBuilderService = Shopware.Service('flowBuilderService');

flowBuilderService.addLabels({
    dropdaySendOrder: 'sw-flow.actions.labelDropdaySendOrder',
});

flowBuilderService.addIcons({
    dropdaySendOrder: 'regular-shopping-bag-alt',
});

flowBuilderService.addActionGroupMapping({
    'action.dropday.send.order': 'order',
});
