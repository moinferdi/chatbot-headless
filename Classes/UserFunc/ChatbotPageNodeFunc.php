<?php

declare(strict_types=1);

namespace Moinferdi\Chatbot\UserFunc;

use Moinferdi\Chatbot\Service\ConfigurationResolver;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * Populates the `page.chatbot` JSON node for headless page responses.
 *
 * Mirrors the classic page.1909 logic: reads the root-page chatbot config
 * and returns a serializable array carrying the widget configuration.
 * The API key is NEVER included.
 *
 * Output shape when enabled:
 *   { "enabled": true, "endpoint": "...", "model": "...", ... }
 * Output shape when disabled:
 *   { "enabled": false }
 */
final class ChatbotPageNodeFunc
{
    private const DEFAULT_START_MESSAGE = 'LLL:EXT:chatbot/Resources/Private/Language/locallang.xlf:widget.startMessage';

    public function __construct(
        private readonly ConfigurationResolver $configResolver,
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    /**
     * Called by TypoScript USER. Returns a JSON-serializable array.
     *
     * @param string $_content Unused (TypoScript convention)
     * @param array $conf TypoScript configuration array
     * @return array{enabled: bool, endpoint?: string, model?: string, startMessage?: string, position?: string, colors?: array{primary: string, background: string, text: string}, labels?: array{title: string, placeholder: string, send: string, close: string, loading: string, error: string, errorEmpty: string, errorNetwork: string, errorDisabled: string, poweredBy: string}}
     */
    public function render(string $_content, array $conf): array
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;

        if (!$request instanceof ServerRequestInterface) {
            return ['enabled' => false];
        }

        $config = $this->configResolver->resolve($request);

        if (!$config->enabled) {
            return ['enabled' => false];
        }

        if (!$config->everywhere) {
            return ['enabled' => false];
        }

        $override = (string)($config->startMessage ?? '');
        $startMessage = $override !== ''
            ? $override
            : $this->localizedDefaultStartMessage($request);

        $labels = $this->buildLabels($request);

        return [
            'enabled' => true,
            'endpoint' => '/chatbot/api/chat',
            'model' => $config->model,
            'startMessage' => $startMessage,
            'position' => $config->position,
            'colors' => [
                'primary' => $config->colorPrimary,
                'background' => $config->colorBackground,
                'text' => $config->colorText,
            ],
            'labels' => $labels,
        ];
    }

    /**
     * @return array{title: string, placeholder: string, send: string, close: string, loading: string, error: string, errorEmpty: string, errorNetwork: string, errorDisabled: string, poweredBy: string}
     */
    private function buildLabels(ServerRequestInterface $request): array
    {
        $languageService = $this->getLanguageService($request);
        $prefix = 'LLL:EXT:chatbot/Resources/Private/Language/locallang.xlf:';

        return [
            'title' => $languageService->sL($prefix . 'widget.title'),
            'placeholder' => $languageService->sL($prefix . 'widget.placeholder'),
            'send' => $languageService->sL($prefix . 'widget.send'),
            'close' => $languageService->sL($prefix . 'widget.close'),
            'loading' => $languageService->sL($prefix . 'widget.loading'),
            'error' => $languageService->sL($prefix . 'widget.error'),
            'errorEmpty' => $languageService->sL($prefix . 'widget.error.empty'),
            'errorNetwork' => $languageService->sL($prefix . 'widget.error.network'),
            'errorDisabled' => $languageService->sL($prefix . 'widget.error.disabled'),
            'poweredBy' => $languageService->sL($prefix . 'widget.poweredBy'),
        ];
    }

    private function localizedDefaultStartMessage(ServerRequestInterface $request): string
    {
        return $this->getLanguageService($request)->sL(self::DEFAULT_START_MESSAGE);
    }

    private function getLanguageService(ServerRequestInterface $request): \TYPO3\CMS\Core\Localization\LanguageService
    {
        $language = $request->getAttribute('language');
        return $language instanceof SiteLanguage
            ? $this->languageServiceFactory->createFromSiteLanguage($language)
            : $this->languageServiceFactory->create('default');
    }
}
