<?php

declare(strict_types=1);

namespace Egircys\DoctrineSafeMigrations\Formatter;

use Egircys\DoctrineSafeMigrations\Result\AnalysisReport;

/**
 * @internal
 */
final readonly class SarifFormatter implements ReportFormatterInterface
{
    public function supports(string $format): bool
    {
        return 'sarif' === strtolower(trim($format));
    }

    public function format(AnalysisReport $report): string
    {
        $rules = [];
        foreach ($report->rules as $rule) {
            $rules[] = [
                'id' => $rule->id,
                'name' => $rule->id,
                'shortDescription' => ['text' => $rule->title],
                'fullDescription' => ['text' => $rule->description],
                'defaultConfiguration' => [
                    'level' => $rule->defaultSeverity->sarifLevel(),
                ],
            ];
        }

        $results = [];
        foreach ($report->violations as $violation) {
            $level = ($violation->isUnanalyzed && $report->failOnUnanalyzed)
                ? 'error'
                : $violation->severity->sarifLevel();

            $results[] = [
                'ruleId' => $violation->ruleId,
                'level' => $level,
                'message' => [
                    'text' => $violation->message."\n\nSafe recipe:\n".trim($violation->recipe),
                ],
                'locations' => [
                    [
                        'physicalLocation' => [
                            'artifactLocation' => [
                                'uri' => str_replace('\\', '/', $violation->filePath),
                            ],
                            'region' => [
                                'startLine' => max(1, $violation->line),
                            ],
                        ],
                    ],
                ],
                'partialFingerprints' => [
                    'primaryLocationLineHash' => $violation->fingerprint,
                ],
                'properties' => [
                    'severity' => $violation->severity->value,
                    'method' => $violation->method,
                    'sql' => $violation->sql,
                    'recipe' => $violation->recipe,
                ],
            ];
        }

        $notifications = [];
        foreach ($report->parseErrors as $error) {
            $notifications[] = [
                'level' => 'error',
                'message' => ['text' => $error->message],
                'locations' => [
                    [
                        'physicalLocation' => [
                            'artifactLocation' => [
                                'uri' => str_replace('\\', '/', $error->filePath),
                            ],
                        ],
                    ],
                ],
            ];
        }

        $run = [
            'tool' => [
                'driver' => [
                    'name' => 'doctrine-safe-migrations',
                    'version' => $report->version,
                    'informationUri' => 'https://github.com/egircys/doctrine-safe-migrations',
                    'rules' => $rules,
                ],
            ],
            'results' => $results,
            'invocations' => [
                [
                    'executionSuccessful' => !$report->hasParseErrors(),
                    'toolExecutionNotifications' => $notifications,
                ],
            ],
        ];

        $sarif = [
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [$run],
        ];

        return json_encode($sarif, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";
    }
}
