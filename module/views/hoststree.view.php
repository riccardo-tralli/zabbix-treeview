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

(new CHtmlPage())
	->setTitle(_('Hosts tree'))
	->setWebLayoutMode($web_layout_mode)
	->setControls((new CTag('nav', true, $controls))->setAttribute('aria-label', _('Content controls')))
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
		'severities' => $data['severities'],
		'refresh_interval' => $data['refresh_interval'],
		'csrf_tokens' => $data['csrf_tokens']
	]).');
'))
	->setOnDocumentReady()
	->show();
