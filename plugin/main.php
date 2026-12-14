<?php
/* Minimal entry point: compatibility and recovery do not load the working module. */
require_once dirname(__FILE__).'/safety.php';
class CbmlSafeFw extends DunePluginFw {
    protected function safety() {return CbmlSafety::context(DuneSystem::$properties);}
    protected function core() {require_once dirname(__FILE__).'/runtime.php';return new CbmlFw();}
    private function action($id,$data=null,$params=null) {return array('handler_string_id'=>$id,'data'=>$data,'params'=>$params,'plugin_name'=>CbmlSafety::ID);}
    private function input($id) {return $this->action('plugin_handle_user_input',null,array('handler_id'=>'cbml','control_id'=>$id));}
    private function label($caption) {return array('name'=>'','title'=>null,'kind'=>'label','specific_def'=>array('caption'=>$caption),'params'=>array('max_lines'=>5));}
    private function button($id,$caption) {return array('name'=>$id,'title'=>null,'kind'=>'button','specific_def'=>array('caption'=>$caption,'width'=>1000,'push_action'=>$this->input($id)),'params'=>null);}
    private function page($report,$disabled) {
        $defs=array($this->label($disabled?'Рабочая часть Медиатеки отключена.':'Работа Медиатеки заблокирована проверкой совместимости.'),
            $this->label('Результат проверки: '.$report['code']),$this->button('safety_check','Повторить проверку'),
            $this->button('safety_confirm','Безопасное отключение'));
        if($report['ok'])$defs[]=$this->button('safety_enable','Разрешить работу после проверки');
        elseif($disabled&&$report['code']!=='DISABLED')$defs[]=$this->label('Очистка могла остаться незавершённой. Устраните причину и повторите безопасное отключение.');
        $defs[]=$this->label('Удалить или обновить плагин можно через штатный список приложений Дуни.');
        return array('view_kind'=>'view_controls','data'=>array('defs'=>$defs,'initial_sel_ndx'=>2,'actions'=>null,'timer'=>null,'params'=>null),'multiple_views_supported'=>false,'archive'=>null,'folder_type'=>null);
    }
    private function confirmation() {
        $yes=$this->button('safety_disable','Отключить и убрать интеграцию');
        $yes['specific_def']['push_action']=$this->action('close_dialog_and_run',array('post_action'=>$this->input('safety_disable')));
        $no=array('name'=>'cancel','title'=>null,'kind'=>'button','specific_def'=>array('caption'=>'Отмена','width'=>400,'push_action'=>$this->action('close_dialog_and_run',array('post_action'=>null))),'params'=>null);
        return $this->action('show_dialog',array('title'=>'Безопасное отключение','defs'=>array($this->label('Фоновые задачи будут остановлены, подключения Медиатеки — убраны. Ключ, кэш и история просмотра сохранятся. Другие плагины и android_apps не изменяются.'),$yes,$no),'initial_sel_ndx'=>2,'close_by_return'=>true,'preferred_width'=>1500));
    }
    public function call_plugin($json) {
        $ctx=json_decode($json,true);if(!is_array($ctx))$ctx=array();
        $op=isset($ctx['op_type_code'])?$ctx['op_type_code']:'';$in=isset($ctx['input_data'])&&is_array($ctx['input_data'])?$ctx['input_data']:array();$id=isset($in['control_id'])?$in['control_id']:'';
        $out=array('op_id'=>isset($ctx['op_id'])?$ctx['op_id']:null,'has_data'=>false,'is_error'=>false,'plugin_cookies'=>isset($ctx['plugin_cookies'])?$ctx['plugin_cookies']:(object)array());
        try {
            $s=$this->safety();
            if($op==='handle_user_input'&&$id==='uninstall') {
                $r=$s->recover(25000);if($r['ok'])$r['private_removed']=$s->purgePrivate();
                $out['safety_cleanup']=$r;return json_encode($out);
            }
            if($op==='handle_user_input'&&$id==='safety_confirm'){$out['has_data']=true;$out['data_type']='gui_action';$out['data']=$this->confirmation();return json_encode($out);}
            if($op==='handle_user_input'&&$id==='safety_disable'){
                $r=$s->recover();$out['safety_cleanup']=$r;$out['has_data']=true;$out['data_type']='gui_action';
                $page=$this->page(array('ok'=>false,'code'=>$r['ok']?'DISABLED':$r['code']),true);
                $out['data']=$this->action('reset_controls',array('defs'=>$page['data']['defs'],'initial_sel_ndx'=>2));return json_encode($out);
            }
            $report=$s->check();
            if($op==='handle_user_input'&&$id==='safety_enable'){$report=$s->enable();if($report['ok']){$out['has_data']=true;$out['data_type']='gui_action';$out['data']=$this->action('plugin_open_folder',array('media_url'=>'home','caption'=>'Медиатека'));return json_encode($out);}}
            if(!$report['ok']||$s->disabled()||$id==='safety_check') {
                if($op==='get_folder_view'||$op==='get_next_folder_view'){$out['has_data']=true;$out['data_type']='plugin_folder_view';$out['data']=$this->page($report,$s->disabled());}
                elseif($id==='safety_check'){$p=$this->page($report,$s->disabled());$out['has_data']=true;$out['data_type']='gui_action';$out['data']=$this->action('reset_controls',array('defs'=>$p['data']['defs'],'initial_sel_ndx'=>2));}
                return json_encode($out);
            }
            $core=$this->core();DunePluginFw::$instance=$this;
            $result=$core->call_plugin($json);DunePluginFw::$instance=$this;
            $parsed=json_decode($result,true);
            if(!is_array($parsed))throw new Exception('CORE_REPLY_INVALID');
            if(isset($core->safetyFailure)&&preg_match('/^(FIRMWARE_|MENU_|SERVICES_|STATE_|DATA_|INTERNAL_|CORE_)/',(string)$core->safetyFailure))throw new Exception('CORE_FAILURE');
            return $result;
        }catch(Exception $e){
            DunePluginFw::$instance=$this;
            if(isset($s))$s->recover();
            if($op==='get_folder_view'||$op==='get_next_folder_view'){$out['has_data']=true;$out['data_type']='plugin_folder_view';$out['data']=$this->page(array('ok'=>false,'code'=>'SAFE_MODE'),true);}
            /* Boot and uninstall failures must never eject the user or block the shell. */
            return json_encode($out);
        }
    }
}
DunePluginFw::$instance=new CbmlSafeFw();
