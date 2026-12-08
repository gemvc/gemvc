<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Core\ApiDocGenerator;
use Gemvc\Core\Documentation\ParameterTableGenerator;
use Gemvc\Core\Documentation\HtmlHelper;
use Gemvc\Core\Documentation\ParameterValidator;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Response;
use Gemvc\Http\HtmlResponse;

/**
 * Renders live HTML API documentation and Postman collection export at `/api/index/document`.
 *
 * Consumes endpoint metadata extracted by {@see ApiDocGenerator} from `app/api/` PHPDoc
 * (`@http`, `@description`, `@example`, `@hidden`), `define*Schema()` calls, and response examples
 * resolved via {@see \Gemvc\Core\Documentation\ResponseExampleResolver}.
 *
 * @deprecated since 5.20.0 Install `gemvc/documentation` (`Gemvc\Documentation\DocumentationRenderer`) for standalone multi-format HTML, OpenAPI 3.1, and Postman 2.1 documentation. Kept in 5.x for backward compatibility.
 */
class Documentation
{
    private ParameterTableGenerator $parameterTableGenerator;
    private HtmlHelper $htmlHelper;
    private ParameterValidator $parameterValidator;

    public function __construct()
    {
        $this->parameterTableGenerator = new ParameterTableGenerator();
        $this->htmlHelper = new HtmlHelper();
        $this->parameterValidator = new ParameterValidator();
    }
    /**
     * @param array<string, array{description: string, endpoints: array<string, array{method: string, url: string, description: string, parameters?: array<string, array{type: string, required: bool}>, urlparams?: array<string, array{type: string, required: bool}>, query_parameters?: array<string, array<string, array{type: string, required: bool}>>, response?: string|false}>}> $documentation
     */
    private function generateHtmlView(array $documentation): string
    {
        return $this->generateHtmlStructure($documentation);
    }

    /** @param array<string, mixed> $documentation */
    private function generateHtmlStructure(array $documentation): string
    {
        $html = <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>API Documentation</title>
            <style>
                {$this->getStyles()}
            </style>
        </head>
        <body>
            <button class="mobile-menu-toggle" onclick="toggleMobileMenu()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M3 12h18M3 6h18M3 18h18"/>
                </svg>
            </button>
            <div class="container">
                <div class="nav-tree">
                    <div class="header-section">
                        <h1>API Documentation</h1>
                        <button onclick="downloadPostmanCollection()" class="export-button">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                <polyline points="7 10 12 15 17 10"/>
                                <line x1="12" y1="15" x2="12" y2="3"/>
                            </svg>
                            Export to Postman
                        </button>
                    </div>
                    <div class="tree-content">
                        {$this->generateTreeNavigation($documentation)}
                    </div>
                </div>
                <div class="content-area">
                    <div id="endpoint-content"></div>
                </div>
            </div>
            <script>
                {$this->getJavaScript($documentation)}
            </script>
        </body>
        </html>
        HTML;

        return $html;
    }

    /** @param array<string, mixed> $documentation */
    private function generateTreeNavigation(array $documentation): string
    {
        if (!$this->parameterValidator->isValidDocumentation($documentation)) {
            return '<p>Invalid documentation structure</p>';
        }

        $html = '';
        foreach ($documentation as $serviceName => $service) {
            if (!is_array($service) || !isset($service['endpoints']) || !is_array($service['endpoints'])) {
                continue;
            }

            $methodsHtml = '';
            foreach ($service['endpoints'] as $methodName => $method) {
                if (!is_string($methodName) || !is_array($method) || !isset($method['method'])) {
                    continue;
                }

                $methodType = $this->parameterValidator->getMethodName($this->parameterValidator->getSafeArray($method));
                $methodsHtml .= $this->htmlHelper->generateMethodNavigation($serviceName, $methodName, $methodType);
            }

            $html .= $this->htmlHelper->generateServiceNavigation($serviceName, $methodsHtml);
        }
        return $html;
    }

    private function getStyles(): string
    {
        $path = __DIR__ . '/Documentation/documentation.css';
        if (is_file($path)) {
            $css = (string)file_get_contents($path);
            return $css;
        }
        return '';
    }

    /** @param array<string, mixed> $documentation */
    private function getJavaScript(array $documentation): string
    {
        $parameterTableJs = $this->parameterTableGenerator->generateJavaScriptFunction();
        $encoded = json_encode(
            $documentation,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
        );
        $docJson = is_string($encoded) ? $encoded : '{}';

        $external = '';
        $externalPath = __DIR__ . '/Documentation/documentation.js';
        if (is_file($externalPath)) {
            $external = (string)file_get_contents($externalPath);
        }

        return "var documentationData = {$docJson};\n{$parameterTableJs}\n{$external}";
    }


    public function show(): JsonResponse
    {
        $generator = new ApiDocGenerator();
        $documentation = $generator->generate();
        return Response::success($documentation);
    }

    public function html(): void
    {
        $generator = new ApiDocGenerator();
        $documentation = $generator->generate();
        header('Content-Type: text/html');
        // Generate HTML view of the documentation
        echo $this->generateHtmlView($documentation);
        die();
    }

    public function htmlResponse(): HtmlResponse
    {
        $generator = new ApiDocGenerator();
        $documentation = $generator->generate();
        $html = $this->generateHtmlView($documentation);
        return new HtmlResponse($html);
    }
} 
