<?php declare(strict_types = 0);

namespace Modules\HostsTree\Actions;

use APP,
	CController,
	CControllerResponseData,
	CMessageHelper;
use Modules\HostsTree\Includes\TreeBuilder;

/**
 * Saves the module settings into the module configuration (module.update, Super admin only).
 *
 * POST: tag, refresh_interval, show_suppressed (0|1), _csrf_token.
 */
class HostsTreeSettingsUpdate extends CController {

	protected function checkInput(): bool {
		/** @var \Modules\HostsTree\Module $module */
		$module = APP::ModuleManager()->getActionModule();

		$ret = $this->validateInput([
			'tag' => 'required|string',
			'refresh_interval' => 'required|in '.implode(',', $module::REFRESH_INTERVALS),
			'show_suppressed' => 'in 0,1'
		]);

		$errors = [];

		if ($ret) {
			$tag = trim($this->getInput('tag'));

			if ($tag === '') {
				$errors[] = _s('Incorrect value for field "%1$s": %2$s.', _('Tag name'), _('cannot be empty'));
			}
			elseif (mb_strlen($tag) > TreeBuilder::MAX_PATH_LENGTH) {
				$errors[] = _s('Incorrect value for field "%1$s": %2$s.', _('Tag name'),
					_s('value is too long, maximum is %1$s characters', TreeBuilder::MAX_PATH_LENGTH)
				);
			}

			$ret = !$errors;
		}

		if (!$ret) {
			$messages = array_merge(array_column(get_and_clear_messages(), 'message'), $errors);

			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot update settings'),
					'messages' => $messages ?: [_('Invalid input.')]
				]
			])]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->getUserType() == USER_TYPE_SUPER_ADMIN;
	}

	protected function doAction(): void {
		/** @var \Modules\HostsTree\Module $module */
		$module = APP::ModuleManager()->getActionModule();

		$module->setConfig(array_replace($module->getConfig(), [
			'tag' => trim($this->getInput('tag')),
			'refresh_interval' => (int) $this->getInput('refresh_interval'),
			'show_suppressed' => (int) $this->getInput('show_suppressed', 0)
		]));

		$errors = array_filter(CMessageHelper::getMessages(),
			static fn(array $message): bool => $message['type'] === CMessageHelper::MESSAGE_TYPE_ERROR
		);

		if ($errors) {
			get_and_clear_messages();

			$output = ['error' => [
				'title' => _('Cannot update settings'),
				'messages' => array_values(array_column($errors, 'message'))
			]];
		}
		else {
			$output = ['success' => ['title' => _('Settings updated')]];
		}

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode($output)]));
	}
}
