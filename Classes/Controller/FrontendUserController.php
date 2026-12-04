<?php

namespace Visol\Newsletterregistration\Controller;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Crypto\Random;
use TYPO3\CMS\Core\Http\PropagateResponseException;
use TYPO3\CMS\Core\Mail\MailMessage;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Http\ForwardResponse;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use Visol\Newsletterregistration\Domain\Model\FrontendUser;
use Visol\Newsletterregistration\Domain\Repository\FrontendUserRepository;

/**
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */
class FrontendUserController extends ActionController
{
    public function __construct(
        protected FrontendUserRepository $frontendUserRepository,
        protected PersistenceManager $persistenceManager,
    ) {
    }

    public function newAction(?FrontendUser $newFrontendUser = null): ResponseInterface
    {
        $this->view->assign('newFrontendUser', $newFrontendUser);
        return $this->htmlResponse();
    }

    /**
     * Requests without form data (e.g. crawlers following the form action URL) are sent back to the form
     * instead of failing with a RequiredArgumentMissingException.
     */
    public function initializeCreateAction(): void
    {
        if (!$this->request->hasArgument('newFrontendUser')) {
            throw new PropagateResponseException($this->redirect('new'), 1764849601);
        }
    }

    public function createAction(FrontendUser $newFrontendUser): ResponseInterface
    {
        if ($this->settings['captcha']['sitekey'] !== '' && $this->settings['captcha']['secretkey'] !== '') {
            if ($this->verifyCaptcha() === false) {
                $this->addFlashMessage(
                    LocalizationUtility::translate('error.captcha', 'newsletterregistration'),
                    '',
                    ContextualFeedbackSeverity::ERROR,
                    false,
                );
                return new ForwardResponse('new');
            }
        }
        /** @var FrontendUser $existingFrontendUser */
        $existingFrontendUser = $this->frontendUserRepository->findOneByEmailAndStoragePageId(
            $newFrontendUser->getEmail(),
            (int) $this->settings['userFolder']
        );
        if ($existingFrontendUser instanceof FrontendUser) {
            if ($existingFrontendUser->isDisable()) {
                // user is disabled, so maybe the opt-in failed - we send an opt-in-email again
                $url = $this->createOptInUri($existingFrontendUser->getUid());
                $optInUri = '<a href="' . $url . '">' . $url . '</a>';
                $emailContent = LocalizationUtility::translate(
                    'createFrontendUser.optInEmail.activate',
                    $this->request->getControllerExtensionName(),
                    [1 => $this->settings['newsletterTitle'], 2 => $optInUri]
                );
                $this->sendEmail($existingFrontendUser->getEmail(), $this->settings['newsletterTitle'], $emailContent);
            } elseif (!empty($this->settings['fieldList'])) {
                // user exists and is active
                // user is editable, we send an edit profile link
                $url = $this->createOptInUri($existingFrontendUser->getUid(), 'edit');
                $optInUri = '<a href="' . $url . '">' . $url . '</a>';
                $emailContent = LocalizationUtility::translate(
                    'createFrontendUser.optInEmail.edit.unsubscribeOnly',
                    $this->request->getControllerExtensionName(),
                    [1 => $this->settings['newsletterTitle'], 2 => $optInUri]
                );
                $this->sendEmail(
                    $existingFrontendUser->getEmail(),
                    $this->settings['newsletterTitle'],
                    $emailContent
                );
            } else {
                // user is not editable, so we send an unsubscribe link
                $url = $this->createOptInUri($existingFrontendUser->getUid(), 'delete');
                $optInUri = '<a href="' . $url . '">' . $url . '</a>';
                $emailContent = LocalizationUtility::translate(
                    'createFrontendUser.optInEmail.edit.unsubscribeOnly',
                    $this->request->getControllerExtensionName(),
                    [1 => $this->settings['newsletterTitle'], 2 => $optInUri]
                );
                $this->sendEmail(
                    $existingFrontendUser->getEmail(),
                    $this->settings['newsletterTitle'],
                    $emailContent
                );
            }
        } else {
            $newFrontendUser->setUsername($newFrontendUser->getEmail());
            $newFrontendUser->setPassword($this->getHashedPassword($this->getRandomPassword()));
            $newFrontendUser->setActivateNewsletter(true);
            $newFrontendUser->setReceiveHtmlMail(true);
            $newFrontendUser->setDisable(true);
            $newFrontendUser->setPid((int) $this->settings['userFolder']);
            $this->frontendUserRepository->add($newFrontendUser);
            $this->persistenceManager->persistAll();
            $url = $this->createOptInUri($newFrontendUser->getUid());
            $optInUri = '<a href="' . $url . '">' . $url . '</a>';
            $emailContent = LocalizationUtility::translate(
                'createFrontendUser.optInEmail.activate',
                $this->request->getControllerExtensionName(),
                [1 => $this->settings['newsletterTitle'], 2 => $optInUri]
            );
            $this->sendEmail($newFrontendUser->getEmail(), $this->settings['newsletterTitle'], $emailContent);
        }

        return $this->redirect('pendingOptIn');
    }

    /**
     * Display information that account was created and opt-in e-mail was sent
     */
    public function pendingOptInAction(): ResponseInterface
    {
        return $this->htmlResponse();
    }

    public function activateAction(string $ruid = '', string $verify = '')
    {
        $frontendUserUid = (int) base64_decode($ruid);
        if ($frontendUserUid === 0) {
            return new ForwardResponse('invalidLink');
        }
        if ($verify === GeneralUtility::makeInstance(HashService::class)->hmac($frontendUserUid, 'changeMe')) {
            $frontendUser = $this->frontendUserRepository->findByUid($frontendUserUid, false);
            if ($frontendUser instanceof FrontendUser) {
                $frontendUser->setDisable(false);
                $this->frontendUserRepository->update($frontendUser);
                $this->persistenceManager->persistAll();
                $successMessage = LocalizationUtility::translate(
                    'activateFrontendUser.success',
                    $this->request->getControllerExtensionName(),
                    [1 => $this->settings['newsletterTitle']]
                );
                $this->addFlashMessage($successMessage);
                return $this->redirect('edit', null, null, $this->request->getArguments());
            }
            return new ForwardResponse('invalidLink');
        }
        return new ForwardResponse('invalidLink');
    }

    /**
     * Display information that the opt-in link provided was invalid
     */
    public function invalidLinkAction(): ResponseInterface
    {
        return $this->htmlResponse();
    }

    public function editAction(string $ruid = '', string $verify = ''): ResponseInterface
    {
        $frontendUserUid = (int) base64_decode($ruid);
        if ($frontendUserUid === 0) {
            return new ForwardResponse('invalidLink');
        }
        if ($verify === GeneralUtility::makeInstance(HashService::class)->hmac($frontendUserUid, 'changeMe')) {
            $frontendUser = $this->frontendUserRepository->findByUid($frontendUserUid);
            if ($frontendUser instanceof FrontendUser) {
                $this->view->assign('frontendUser', $frontendUser);
                $this->view->assign('unsubscribeUri', $this->createOptInUri($frontendUserUid, 'delete'));
                $this->view->assign('verify', $verify);
                if (!empty($this->settings['fieldList'])) {
                    // If fields need to be rendered, pass the names of the fields to the view
                    $this->view->assign(
                        'fieldsToRender',
                        GeneralUtility::trimExplode(',', $this->settings['fieldList'])
                    );
                }
            } else {
                return new ForwardResponse('invalidLink');
            }
        } else {
            return new ForwardResponse('invalidLink');
        }
        return $this->htmlResponse();
    }

    /**
     * Requests without form data are answered like an invalid update instead of failing with a
     * RequiredArgumentMissingException.
     */
    public function initializeUpdateAction(): void
    {
        if (!$this->request->hasArgument('frontendUser')) {
            throw new PropagateResponseException($this->redirect('updateError'), 1764849602);
        }
    }

    public function updateAction(FrontendUser $frontendUser, string $verify = ''): ResponseInterface
    {
        if ($verify === GeneralUtility::makeInstance(HashService::class)->hmac($frontendUser->getUid(), 'changeMe')) {
            $this->frontendUserRepository->update($frontendUser);
            $this->persistenceManager->persistAll();
            $successMessage = LocalizationUtility::translate(
                'updateFrontendUser.success',
                $this->request->getControllerExtensionName()
            );
            $this->addFlashMessage($successMessage);
            return $this->redirect(
                'edit',
                null,
                null,
                ['verify' => $verify, 'ruid' => base64_encode($frontendUser->getUid())]
            );
        }
        return new ForwardResponse('updateError');
    }

    /**
     * Display information that updating the user was denied
     */
    public function updateErrorAction(): ResponseInterface
    {
        return $this->htmlResponse();
    }

    public function deleteAction(string $ruid = '', string $verify = ''): ResponseInterface
    {
        $frontendUserUid = (int) base64_decode($ruid);
        if ($frontendUserUid === 0) {
            return new ForwardResponse('deleteError');
        }

        if ($verify === GeneralUtility::makeInstance(HashService::class)->hmac($frontendUserUid, 'changeMe')) {
            $frontendUser = $this->frontendUserRepository->findByUid($frontendUserUid);
            if ($frontendUser instanceof FrontendUser) {
                $this->frontendUserRepository->remove($frontendUser);
                $this->persistenceManager->persistAll();
            } else {
                return new ForwardResponse('deleteError');
            }
        } else {
            return new ForwardResponse('deleteError');
        }
        return $this->htmlResponse();
    }

    /**
     * Display information that deleting the user was denied
     */
    public function deleteErrorAction(): ResponseInterface
    {
        return $this->htmlResponse();
    }

    protected function createOptInUri(int $uid, string $action = 'activate'): string
    {
        $arguments = [
            'tx_newsletterregistration_newsletterregistration' => [
                'controller' => 'FrontendUser',
                'action' => $action,
                'ruid' => base64_encode($uid),
                'verify' => GeneralUtility::makeInstance(HashService::class)->hmac($uid, 'changeMe'),
            ],
        ];

        return $this->uriBuilder->reset()->setCreateAbsoluteUri(true)->setArguments($arguments)->build();
    }

    protected function sendEmail(string $email, string $subject, string $content, string $replyTo = '', string $returnPath = ''): bool
    {
        /** @var MailMessage $message */
        $message = GeneralUtility::makeInstance(MailMessage::class);
        $message->addTo($email);
        $message->setFrom([$this->settings['sender']['email'] => $this->settings['sender']['name']]);

        $contentBeforeWrap = '
<html>
	<head>
		<style type="text/css">
			<!--
			body {
				font-family: Arial, Helvetica, sans-serif;
				font-size: 14px;
			}
			-->
		</style>
	</head>
	<body>
		';
        $contentAfterWrap = '
	</body>
</html>';
        $signature = '
			<hr />
			<p>' . $this->settings['sender']['name'] . ' | <a href="' . $this->settings['sender']['linkUrl'] . '" target="_blank">' . $this->settings['sender']['linkText'] . '</a></p>';
        $message->setSubject($subject);
        $message->html($contentBeforeWrap . $content . $signature . $contentAfterWrap);
        $message->text($content);
        $message->send();
        return $message->isSent();
    }

    protected function getRandomPassword(): string
    {
        $randomPassword = GeneralUtility::makeInstance(Random::class)->generateRandomBytes(32);
        $hashInstance = GeneralUtility::makeInstance(PasswordHashFactory::class)->getDefaultHashInstance('FE');
        return $hashInstance->getHashedPassword($randomPassword);
    }

    protected function verifyCaptcha(): bool
    {
        $sitekey = $this->settings['captcha']['sitekey'] ?? '';
        $secretkey = $this->settings['captcha']['secretkey'] ?? '';

        if (empty($secretkey)) {
            return true;
        }

        $parsedBody = $this->request->getParsedBody();
        $parsedBody = is_array($parsedBody) ? $parsedBody : [];
        $solution = $parsedBody['frc-captcha-solution'] ?? '';
        if (empty($solution) || $solution === '.UNSTARTED' || $solution === '.FETCHING') {
            return false;
        }

        try {
            $requestFactory = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Http\RequestFactory::class);
            $response = $requestFactory->request(
                'https://eu-api.friendlycaptcha.eu/api/v1/siteverify',
                'POST',
                [
                    'headers' => ['Content-Type' => 'application/json; charset=UTF-8'],
                    'body' => json_encode([
                        'solution' => $solution,
                        'secret' => $secretkey,
                        'sitekey' => $sitekey,
                    ]),
                ]
            );
            $data = json_decode((string)$response->getBody(), true);
            return ($data['success'] ?? false) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function getHashedPassword(string $password): string
    {
        $hashInstance = GeneralUtility::makeInstance(PasswordHashFactory::class)->getDefaultHashInstance('FE');
        return $hashInstance->getHashedPassword($password);
    }
}
