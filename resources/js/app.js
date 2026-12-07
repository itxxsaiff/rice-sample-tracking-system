import * as bootstrap from 'bootstrap';
import { initUi } from './modules/ui';
import { initImageInputs } from './modules/images';
import { initPickers } from './modules/picker';
import { initBagCounts } from './modules/bag-count';
import { initDispatchGroups } from './modules/dispatch-groups';
import { initQuickAdd } from './modules/quick-add';
import { initSampleRows } from './modules/sample-rows';
import { initResponseForm } from './modules/response';
import { initOfflineBridge } from './offline/bridge';
import { initAssistant } from './modules/assistant';
import { initLotFields } from './modules/lot-fields';

window.bootstrap = bootstrap;

document.addEventListener('DOMContentLoaded', () => {
    initUi();
    initImageInputs();
    initPickers();
    initDispatchGroups();
    initBagCounts();
    initQuickAdd();
    initSampleRows();
    initResponseForm();
    initOfflineBridge();
    initAssistant();
    initLotFields();
});
