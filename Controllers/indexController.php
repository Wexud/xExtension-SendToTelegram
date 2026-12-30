<?php

class FreshExtension_SendToTelegram_Controller extends FreshRSS_index_Controller {
	public function aboutAction() {
		Minz_View::prependTitle(_t('ext.sendtotelegram.about.title') . ' · ');
	}
}
