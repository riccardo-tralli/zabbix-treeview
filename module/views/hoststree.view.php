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
	)
	->addItem(get_icon('kioskmode', ['mode' => $web_layout_mode]));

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
					->addItem(
						(new CSpan([_('Folders from host tag'), ': ', (new CSpan($data['tag']))->addClass('hoststree-tag')]))
							->addClass(ZBX_STYLE_GREY)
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
		'csrf_tokens' => $data['csrf_tokens']
	]).');
'))
	->setOnDocumentReady()
	->show();
