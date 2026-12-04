import { Application } from '@hotwired/stimulus';
import ConfirmController from './controllers/confirm_controller.js';
import './styles/confirm.css';

// EasyAdmin does not load app.js. Start a tiny Stimulus app with only the
// confirm controller so cancel / disable / enable forms can use the themed
// modal. Do not import stimulus_bootstrap.js here: that also starts Turbo,
// which fights EasyAdmin's own navigation.
const application = Application.start();
application.register('confirm', ConfirmController);