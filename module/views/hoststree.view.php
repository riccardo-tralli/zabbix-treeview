<?php declare(strict_types = 0);

/**
 * @var CView $this
 * @var array $data
 */

$this->addCssFile(
	(new CUrl($this->getAssetsPath().'/css/hoststree.css'))
		->setArgument('v', (string) filemtime(__DIR__.'/../assets/css/hoststree.css'))
		->getUrl()
);

$this->includeJsFile('class.hoststree.js.php');
$this->includeJsFile('hoststree.view.js.php');

$this->enableLayoutModes();
$web_layout_mode = $this->getLayoutMode();

$controls = new CList();

if ($data['editable']['enabled']) {
	$controls->addItem(
		(new CSimpleButton(_('New folder')))
			->addClass('js-hoststree-new-folder')
	);
}

$controls
	->addItem(
		(new CSimpleButton(_('Expand all')))
			->addClass(ZBX_STYLE_BTN_ALT)
			->addClass('js-hoststree-expand-all')
	)
	->addItem(
		(new CSimpleButton(_('Collapse all')))
			->addClass(ZBX_STYLE_BTN_ALT)
			->addClass('js-hoststree-collapse-all')
	);

if ($data['can_configure']) {
	$controls->addItem(
		(new CSimpleButton())
			->addClass(ZBX_STYLE_BTN_ICON)
			->addClass(ZBX_ICON_COG_FILLED)
			->addClass('js-hoststree-settings')
			->setTitle(_('Settings'))
			->setAttribute('aria-label', _('Settings'))
	);
}

$controls->addItem(get_icon('kioskmode', ['mode' => $web_layout_mode]));

$toolbar_info = [
	_('Folders from host tag'), ': ', (new CSpan($data['tag']))->addClass('hoststree-tag'),
	' · ', _s('Refresh every %1$s', secondsToPeriod($data['refresh_interval']))
];

if ($data['show_suppressed']) {
	$toolbar_info[] = ' · '._('suppressed problems included');
}

// Filter, laid out like the Zabbix list filters (CFilter). Filtering runs in the browser on the data already loaded
// (no extra API calls): fields apply as they change, Apply and Enter apply at once, nothing reloads the page.
$severity_options = [new CSelectOption(-1, _('Any'))];

foreach ($data['severities'] as $severity => $info) {
	$severity_options[] = new CSelectOption($severity, $info['name']);
}

$filter_values = $data['filter'];

$filter = (new CFilter())
	->setId('hoststree-filter')
	->setActiveTab($filter_values['active'])
	->hideFilterButtons()
	->addFilterTab(_('Filter'), [
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Name'), 'hoststree-filter-search'),
				new CFormField(
					(new CTextBox('filter_search', $filter_values['search'], false, 255))
						->setId('hoststree-filter-search')
						->setWidth(ZBX_TEXTAREA_MEDIUM_WIDTH)
						->setAttribute('placeholder', _('host or folder name'))
						->setAttribute('autocomplete', 'off')
				)
			])
			->addItem([
				new CLabel(_('Minimum severity'), 'label-hoststree-filter-severity'),
				new CFormField(
					(new CSelect('filter_severity'))
						->setId('hoststree-filter-severity')
						->setFocusableElementId('label-hoststree-filter-severity')
						->setValue($filter_values['severity'])
						->addOptions($severity_options)
				)
			]),
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Status'), 'hoststree-filter-status'),
				new CFormField(
					(new CRadioButtonList('filter_status', (int) $filter_values['status']))
						->setId('hoststree-filter-status')
						->addValue(_('Any'), -1)
						->addValue(_('Enabled'), HOST_STATUS_MONITORED)
						->addValue(_('Disabled'), HOST_STATUS_NOT_MONITORED)
						->setModern()
				)
			])
			->addItem([
				new CLabel(_('Maintenance'), 'hoststree-filter-maintenance'),
				new CFormField(
					(new CRadioButtonList('filter_maintenance', (int) $filter_values['maintenance']))
						->setId('hoststree-filter-maintenance')
						->addValue(_('Any'), -1)
						->addValue(_('In maintenance'), HOST_MAINTENANCE_STATUS_ON)
						->addValue(_('Not in maintenance'), HOST_MAINTENANCE_STATUS_OFF)
						->setModern()
				)
			])
			->addItem([
				new CLabel(_('Unacknowledged only'), 'hoststree-filter-acknowledgement'),
				new CFormField(
					(new CCheckBox('filter_acknowledgement', ZBX_ACK_STATUS_UNACK))
						->setId('hoststree-filter-acknowledgement')
						->setChecked($filter_values['acknowledgement'] == ZBX_ACK_STATUS_UNACK)
				)
			])
	], (new CDiv())
		->addClass(ZBX_STYLE_FILTER_FORMS)
		->addItem(
			(new CSubmitButton(_('Apply'), 'filter_set', 1))->addClass('js-hoststree-filter-apply')
		)
		->addItem(
			(new CSimpleButton(_('Reset')))
				->addClass(ZBX_STYLE_BTN_ALT)
				->addClass('js-hoststree-filter-reset')
		)
	);

(new CHtmlPage())
	->setTitle(_('Hosts tree'))
	->setWebLayoutMode($web_layout_mode)
	->setControls((new CTag('nav', true, $controls))->setAttribute('aria-label', _('Content controls')))
	->addItem($filter)
	->addItem(
		(new CDiv())
			->addClass(ZBX_STYLE_TABLE_FORMS_CONTAINER)
			->addClass('hoststree-wrapper')
			->addItem(
				(new CDiv())
					->addClass('hoststree-toolbar')
					->addItem((new CSpan($toolbar_info))->addClass(ZBX_STYLE_GREY))
					->addItem(
						(new CSpan())
							->setId('hoststree-filter-summary')
							->addClass('hoststree-filter-summary')
							->setAttribute('aria-live', 'polite')
					)
					->addItem(
						(new CSpan())
							->setId('hoststree-updated')
							->addClass(ZBX_STYLE_GREY)
							->addClass('hoststree-updated')
							->setAttribute('aria-live', 'polite')
					)
			)
			->addItem(
				(new CDiv())
					->setId('hoststree-selection')
					->addClass('hoststree-selection')
					->setAttribute('role', 'region')
					->setAttribute('aria-label', _('Selected hosts'))
					->setAttribute('hidden', 'hidden')
					->addItem(
						(new CSpan())
							->addClass('hoststree-selection-count')
							->setAttribute('aria-live', 'polite')
					)
					->addItem(
						(new CSimpleButton(_('Move to').'…'))
							->addClass(ZBX_STYLE_BTN_ALT)
							->addClass('js-hoststree-selection-move')
					)
					->addItem(
						(new CSimpleButton(_('Clear selection')))
							->addClass(ZBX_STYLE_BTN_LINK)
							->addClass('js-hoststree-selection-clear')
					)
					->addItem(
						(new CSpan(_('Click tiles or press Space on a host name to select, Shift for a range, Esc to clear.')))
							->addClass(ZBX_STYLE_GREY)
							->addClass('hoststree-selection-help')
					)
			)
			->addItem((new CDiv())->setId('hoststree'))
	)
	->show();

(new CScriptTag('
	view.init('.json_encode([
		'tree' => $data['tree'],
		'hosts' => (object) $data['hosts'],
		'expanded' => $data['expanded'],
		'filter' => $data['filter'],
		'severities' => $data['severities'],
		'editable' => $data['editable'],
		'show_suppressed' => (bool) $data['show_suppressed'],
		'tag' => $data['tag'],
		'refresh_interval' => $data['refresh_interval'],
		'csrf_tokens' => $data['csrf_tokens']
	]).');
'))
	->setOnDocumentReady()
	->show();
