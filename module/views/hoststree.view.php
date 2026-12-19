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

$controls = (new CList())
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

// Filter bar: filtering runs in the browser on the data already loaded (no extra API calls).
$severity_options = [new CSelectOption(-1, _('Any'))];

foreach ($data['severities'] as $severity => $info) {
	$severity_options[] = new CSelectOption($severity, $info['name']);
}

$filter = $data['filter'];

$filter_bar = (new CDiv())
	->addClass('hoststree-filter')
	->setAttribute('role', 'search')
	->addItem(
		(new CTextBox('filter_search', $filter['search'], false, 255))
			->setId('hoststree-filter-search')
			->addClass('hoststree-filter-search')
			->setWidth(ZBX_TEXTAREA_FILTER_STANDARD_WIDTH)
			->setAttribute('placeholder', _('Search hosts or folders'))
			->setAttribute('aria-label', _('Search hosts or folders'))
			->setAttribute('autocomplete', 'off')
	)
	->addItem([
		new CLabel(_('Minimum severity'), 'label-hoststree-filter-severity'),
		(new CSelect('filter_severity'))
			->setId('hoststree-filter-severity')
			->setFocusableElementId('label-hoststree-filter-severity')
			->setValue($filter['severity'])
			->addOptions($severity_options)
	])
	->addItem([
		new CLabel(_('Status'), 'label-hoststree-filter-status'),
		(new CSelect('filter_status'))
			->setId('hoststree-filter-status')
			->setFocusableElementId('label-hoststree-filter-status')
			->setValue($filter['status'])
			->addOptions(CSelect::createOptionsFromArray([
				-1 => _('Any'),
				HOST_STATUS_MONITORED => _('Enabled'),
				HOST_STATUS_NOT_MONITORED => _('Disabled')
			]))
	])
	->addItem([
		new CLabel(_('Maintenance'), 'label-hoststree-filter-maintenance'),
		(new CSelect('filter_maintenance'))
			->setId('hoststree-filter-maintenance')
			->setFocusableElementId('label-hoststree-filter-maintenance')
			->setValue($filter['maintenance'])
			->addOptions(CSelect::createOptionsFromArray([
				-1 => _('Any'),
				HOST_MAINTENANCE_STATUS_ON => _('In maintenance'),
				HOST_MAINTENANCE_STATUS_OFF => _('Not in maintenance')
			]))
	])
	->addItem(
		(new CSimpleButton(_('Reset')))
			->addClass(ZBX_STYLE_BTN_LINK)
			->addClass('js-hoststree-filter-reset')
	)
	->addItem(
		(new CSpan())
			->setId('hoststree-filter-summary')
			->addClass('hoststree-filter-summary')
			->setAttribute('aria-live', 'polite')
	);

(new CHtmlPage())
	->setTitle(_('Hosts tree'))
	->setWebLayoutMode($web_layout_mode)
	->setControls((new CTag('nav', true, $controls))->setAttribute('aria-label', _('Content controls')))
	->addItem(
		(new CDiv())
			->addClass(ZBX_STYLE_TABLE_FORMS_CONTAINER)
			->addClass('hoststree-wrapper')
			->addItem($filter_bar)
			->addItem(
				(new CDiv())
					->addClass('hoststree-toolbar')
					->addItem((new CSpan($toolbar_info))->addClass(ZBX_STYLE_GREY))
					->addItem(
						(new CSpan())
							->setId('hoststree-updated')
							->addClass(ZBX_STYLE_GREY)
							->addClass('hoststree-updated')
							->setAttribute('aria-live', 'polite')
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
		'refresh_interval' => $data['refresh_interval'],
		'csrf_tokens' => $data['csrf_tokens']
	]).');
'))
	->setOnDocumentReady()
	->show();
