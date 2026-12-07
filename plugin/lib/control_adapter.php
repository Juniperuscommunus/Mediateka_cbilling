<?php
/* Adapter for the stock ControlFactory callback contract. */
class CbmlControlHandler implements UserInputHandler {
    public function get_handler_id() { return 'cbml'; }
    public function handle_user_input(&$input, &$cookies) { return DunePluginFw::$instance->input((array)$input); }
}
