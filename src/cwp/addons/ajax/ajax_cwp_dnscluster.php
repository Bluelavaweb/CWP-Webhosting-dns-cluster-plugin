<?php
if(!isset($ajax_file)){echo "invalid access";exit();}
// loader_ajax.php?ajax=cwp_dnscluster&acc=<action>
require_once dirname(__DIR__, 2) . '/modules/cwp_dnscluster/lib.php';
cwp_dnscluster_dispatch(is_string($_GET['acc'] ?? null) ? $_GET['acc'] : '');
