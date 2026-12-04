import { Application } from '@hotwired/stimulus';
import ConfirmController from './controllers/confirm_controller.js';

// EasyAdmin does not load app.js.
// The modal styles (styles/confirm.css) are added as a normal <link> in
// DashboardController::configureAssets(): importing CSS from JS makes
// AssetMapper use a data: URL module, which the strict CSP blocks, and then
// this whole file never runs.
// Start a tiny Stimulus app with only the
// confirm controller so cancel / disable / enable forms can use the themed
// modal. Do not import stimulus_bootstrap.js here: that also starts Turbo,
// which fights EasyAdmin's own navigation.
const application = Application.start();
application.register('confirm', ConfirmController);