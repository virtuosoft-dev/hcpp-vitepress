<?php

declare(strict_types=1);

namespace Hestia\WebApp\Installers\VitePress;

use Hestia\WebApp\BaseSetup;
use Hestia\WebApp\InstallationTarget\InstallationTarget;
use RuntimeException;

class VitePressSetup extends BaseSetup {
    private const SUPPORTED_NODE_MAJORS = ['18', '20', '22', '24'];

    private const NODE_LABELS = [
        '18' => 'v18 - Hydrogen (LTS)',
        '20' => 'v20 - Iron (LTS)',
        '22' => 'v22 - Jod (LTS)',
        '24' => 'v24 - Krypton (LTS)',
    ];

    protected array $info = [
        "name" => "VitePress",
        "group" => "ssg",
        "version" => "latest",
        "thumbnail" => "vp-thumb.png",
    ];

    protected array $config = [
        "form" => [
            "vitepress_folder" => [
                "type" => "text",
                "value" => "/",
                "placeholder" => "/",
                "label" => "Install Directory",
            ],
            "nodeJS_version" => [
                "type" => "select",
                "value" => "v24",
                "label" => "NodeJS Version",
                "options" => [
                    "v18" => self::NODE_LABELS['18'],
                    "v20" => self::NODE_LABELS['20'],
                    "v22" => self::NODE_LABELS['22'],
                    "v24" => self::NODE_LABELS['24'],
                ],
            ],
        ],
        "database" => false,
        "resources" => [],
        "server" => [
            "nginx" => [],
            "php" => [
                "supported" => ["8.1", "8.2", "8.3", "8.4", "8.5"],
            ],
        ],
    ];

    /**
     * Offer only the NodeJS majors that are actually installed for NodeApp.
     */
    public function getConfig(string $section = ''): mixed {
        $config = parent::getConfig($section);

        if ($section !== '' && $section !== 'form') {
            return $config;
        }

        $form = $section === '' ? $config['form'] : $config;
        $installed = [];
        foreach (glob('/opt/nvm/versions/node/v*', GLOB_ONLYDIR) ?: [] as $dir) {
            $version = ltrim(basename($dir), 'v');
            $major = strtok($version, '.');
            if ($major !== false && in_array($major, self::SUPPORTED_NODE_MAJORS, true)) {
                // Non-numeric option keys: Hestia's form template uses the key as the
                // option value and compares it against "value" to pick the default.
                $installed["v$major"] = self::NODE_LABELS[$major] ?? "v$major";
            }
        }

        if (!empty($installed)) {
            ksort($installed, SORT_STRING);
            $form['nodeJS_version']['options'] = $installed;
            if (!isset($installed[(string) $form['nodeJS_version']['value']])) {
                $form['nodeJS_version']['value'] = (string) array_key_last($installed);
            }
        }

        if ($section === '') {
            $config['form'] = $form;
            return $config;
        }
        return $form;
    }

    protected function setupApplication(InstallationTarget $target, array $options): void {
        global $hcpp;

        $options['user'] = $this->appcontext->user();
        $options['domain'] = $target->domain->domainName;

        $result = trim(
            (string) $hcpp->run(
                'v-invoke-plugin vitepress_setup ' . escapeshellarg(json_encode($options)),
            ),
        );
        if (preg_match('/^ERROR:\s*(.*)$/m', $result, $matches)) {
            throw new RuntimeException($matches[1]);
        }
    }
}
