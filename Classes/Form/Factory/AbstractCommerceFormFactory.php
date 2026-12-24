<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Form\Factory;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Form\Domain\Factory\ArrayFormFactory;
use TYPO3\CMS\Form\Domain\Model\FormDefinition;
use WapplerSystems\Commerce\Form\Event\ModifyCommerceFormEvent;

/**
 * Base of the shop forms (EXT:form / wapplersystems/form). The form definition is a YAML file in
 * Resources/Private/Forms/ (an integrator can point the site setting commerce.forms.<form> to an own copy); the
 * controller passes runtime data under the key "commerce" of the override configuration. The factory adds the dynamic
 * parts (order lines, methods, countries, field rules), resolves "LLL:" labels for the site language, lets project code
 * change the definition (ModifyCommerceFormEvent) and builds it with the array factory.
 *
 * The runtime data stays available to finishers and validators as renderingOptions.commerce.
 */
abstract class AbstractCommerceFormFactory extends ArrayFormFactory
{
    public const CONTEXT = 'commerce';

    private ?EventDispatcherInterface $commerceEventDispatcher = null;
    private ?LanguageServiceFactory $languageServiceFactory = null;

    public function injectCommerceEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->commerceEventDispatcher = $eventDispatcher;
    }

    public function injectLanguageServiceFactory(LanguageServiceFactory $languageServiceFactory): void
    {
        $this->languageServiceFactory = $languageServiceFactory;
    }

    /** Short name of the form for events and settings: "return", "checkout", ... */
    abstract protected function getFormType(): string;

    /**
     * Adds the dynamic parts to the definition.
     *
     * @param array<string, mixed> $configuration
     * @param array<string, mixed> $context runtime data of the controller
     * @return array<string, mixed>
     */
    abstract protected function extend(array $configuration, array $context, ?ServerRequestInterface $request): array;

    /**
     * After the listeners: the parts that must also cover fields a listener added (default values, review page).
     *
     * @param array<string, mixed> $configuration
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    protected function afterModify(array $configuration, array $context): array
    {
        return $configuration;
    }

    public function build(array $configuration, ?string $prototypeName = null, ?ServerRequestInterface $request = null): FormDefinition
    {
        $context = is_array($configuration[self::CONTEXT] ?? null) ? $configuration[self::CONTEXT] : [];
        unset($configuration[self::CONTEXT]);
        $configuration = $this->extend($configuration, $context, $request);
        $configuration = $this->commerceEventDispatcher->dispatch(new ModifyCommerceFormEvent($this->getFormType(), $configuration, $context, $request))->configuration;
        $configuration = $this->afterModify($configuration, $context);
        $configuration = $this->translate($configuration, $request);
        $configuration = self::markRequired($configuration);
        $configuration['renderingOptions'][self::CONTEXT] = $context;
        return parent::build($configuration, $prototypeName, $request);
    }

    /**
     * The renderables of a page/fieldset as identifier => index, for inserting or changing elements.
     *
     * @param list<array<string, mixed>> $renderables
     */
    protected static function indexOf(array $renderables, string $identifier): ?int
    {
        foreach ($renderables as $index => $renderable) {
            if (($renderable['identifier'] ?? null) === $identifier) {
                return $index;
            }
        }
        return null;
    }

    /**
     * Applies $callback to the element $identifier anywhere in the tree; a callback returning null removes it.
     *
     * @param array<string, mixed> $element
     * @param callable(array<string, mixed>): ?array<string, mixed> $callback
     * @return array<string, mixed>
     */
    protected static function changeElement(array $element, string $identifier, callable $callback): array
    {
        if (!isset($element['renderables']) || !is_array($element['renderables'])) {
            return $element;
        }
        $renderables = [];
        foreach ($element['renderables'] as $child) {
            if (($child['identifier'] ?? null) === $identifier) {
                $child = $callback($child);
                if ($child === null) {
                    continue;
                }
            } else {
                $child = self::changeElement($child, $identifier, $callback);
            }
            $renderables[] = $child;
        }
        $element['renderables'] = $renderables;
        return $element;
    }

    /**
     * Fields with a NotEmpty validator get the HTML attribute "required" (browser check, announced by screen readers).
     * The form editor sets it itself; definitions written by hand or changed by listeners would miss it.
     */
    private static function markRequired(array $element): array
    {
        if (in_array('NotEmpty', array_column($element['validators'] ?? [], 'identifier'), true) && ($element['type'] ?? '') !== 'Form') {
            $element['properties']['fluidAdditionalAttributes']['required'] = 'required';
        }
        if (isset($element['renderables']) && is_array($element['renderables'])) {
            $element['renderables'] = array_map(self::markRequired(...), $element['renderables']);
        }
        return $element;
    }

    /** Every string value starting with "LLL:" is translated for the language of the request. */
    private function translate(array $configuration, ?ServerRequestInterface $request): array
    {
        $language = $request?->getAttribute('language');
        $languageService = $language instanceof SiteLanguage
            ? $this->languageServiceFactory->createFromSiteLanguage($language)
            : $this->languageServiceFactory->create('default');
        array_walk_recursive($configuration, static function (mixed &$value) use ($languageService): void {
            if (is_string($value) && str_starts_with($value, 'LLL:')) {
                $value = $languageService->sL($value) ?: $value;
            }
        });
        return $configuration;
    }
}
