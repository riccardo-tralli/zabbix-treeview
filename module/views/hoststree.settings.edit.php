<?php declare(strict_types = 0);

/**
 * Settings dialog of the Hosts tree module (JSON response for PopUp()).
 *
 * @var CView $this
 * @var array $data
 */

$refresh_options = [];

foreach ($data['refresh_intervals'] as $interval) {
	$refresh_options[] = new CSelectOption($interval, $interval == 0
		? _s('User setting (%1$s)', secondsToPeriod($data['user_refresh']))
		: secondsToPeriod($interval)
	);
}

$form = (new CForm())
	->setId('hoststree-settings-form')
	->setName('hoststree_settings')
	->addItem((new CVar(CSRF_TOKEN_NAME, $data['csrf_token']))->removeId())
	->addItem((new CSubmitButton())->addClass(ZBX_STYLE_FORM_SUBMIT_HIDDEN))
	->addItem(
		(new CFormGrid())
			->addItem([
				(new CLabel(_('Tag name'), 'hoststree-tag'))->setAsteriskMark(),
				new CFormField([
					(new CTextBox('tag', $data['tag'], false, 255))
						->setId('hoststree-tag')
						->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
						->setAttribute('autofocus', 'autofocus')
						->setAriaRequired(),
					(new CDiv(_('Host tag whose value is the folder path, e.g. Milano/LAN/Server.')))
						->addClass(ZBX_STYLE_GREY)
				])
			])
			->addItem([
				new CLabel(_('Refresh interval'), 'label-hoststree-refresh'),
				new CFormField(
					(new CSelect('refresh_interval'))
						->setId('hoststree-refresh')
						->setFocusableElementId('label-hoststree-refresh')
						->setValue($data['refresh_interval'])
						->addOptions($refresh_options)
				)
			])
			->addItem([
				new CLabel(_('Count suppressed problems'), 'hoststree-show-suppressed'),
				new CFormField(
					(new CCheckBox('show_suppressed', '1'))
						->setId('hoststree-show-suppressed')
						->setChecked($data['show_suppressed'])
						->setUncheckedValue('0')
				)
			])
	);

$output = [
	'header' => _('Hosts tree settings'),
	'body' => $form->toString(),
	'buttons' => [
		[
			'title' => _('Update'),
			'class' => 'js-submit',
			'keepOpen' => true,
			'isSubmit' => true
		]
	],
	'script_inline' => getPagePostJs().$this->readJsFile('hoststree.settings.edit.js.php'),
	'dialogue_class' => 'modal-popup-generic'
];

if ($data['user']['debug_mode'] == GROUP_DEBUG_MODE_ENABLED) {
	CProfiler::getInstance()->stop();
	$output['debug'] = CProfiler::getInstance()->make()->toString();
}

echo json_encode($output);
