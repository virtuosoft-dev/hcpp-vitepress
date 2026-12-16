<?php
/**
 * Extend the HestiaCP Pluginable object with our VitePress object for
 * allocating VitePress instances.
 * 
 * @author Virtuosoft/Stephen J. Carnam
 * @license AGPL-3.0, for other licensing options contact support@virtuosoft.com
 * @link https://github.com/virtuosoft-dev/hcpp-vitepress
 * 
 */

if ( ! class_exists( 'VitePress') ) {
    class VitePress extends HCPP_Hooks {
        public $supported = ['18', '20', '22', '24'];
        private $pending_rebuild = null;

        /**
         * Customize VitePress install screen
         */ 
        public function hcpp_add_webapp_xpath( $xpath ) {
            if ( ! ( isset( $_GET['app'] ) && $_GET['app'] == 'VitePress' ) ) return $xpath;
            if ( ! isset( $_SESSION['user'] ) ) return $xpath;
            global $hcpp;

            // Check for bash shell user
            $user = $_SESSION['user'];
            if ( isset( $_SESSION['look'] ) && $_SESSION['look'] != '' ) {
                $user = $_SESSION['look'];
            }
            $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $user );
            $domain = isset( $_GET['domain'] ) ? $_GET['domain'] : '';
            $domain = preg_replace( '/[^a-zA-Z0-9\.\-]/', '', $domain );

            $shell = '';
            $user_info = $hcpp->run( "v-list-user " . escapeshellarg( $user ) . " json" );
            if ( is_array( $user_info ) && isset( $user_info[$user]['SHELL'] ) ) {
                $shell = $user_info[$user]['SHELL'];
            }

            $notice = '';
            if ( $shell != 'bash' ) {
                $style = '<style>div.u-mb10, button[form="main-form"]{display:none;}</style>';
                $notice = '<div class="u-mb10">Cannot continue. User "' . htmlspecialchars( $user, ENT_QUOTES ) . '" must have bash login ability.</div>';
            } else {
                $style = '<style>#webapp_php_version, label[for="webapp_php_version"]{display:none;}</style>';
                $notice = '<div class="u-mb10">
                              The VitePress instance lives inside the "nodeapp" folder (next to "public_html"). It can be a
                              standalone instance in the domain root, or in a subfolder using the <b>Install Directory</b> 
                              field above.
                          </div>';

                // Remove Hestia's public_html related data loss alert if present; VitePress lives in nodeapp
                $alert_divs = $xpath->query( '//div[@role="alert"][.//p[contains(., "Data Loss Warning")]]' );
                foreach ( iterator_to_array( $alert_divs ) as $alert_div ) {
                    $alert_div->parentNode->removeChild( $alert_div );
                }

                // Insert our own alert about non-empty nodeapp folder
                $folder = "/home/$user/web/$domain/nodeapp";
                if ( is_dir( $folder ) && iterator_count( new \FilesystemIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) > 0 ) {
                    $notice .= '<div class="alert alert-info u-mb10" role="alert">
                            <i class="fas fa-info"></i>
                            <div>
                                <p class="u-mb10">Data Loss Warning!</p>
                                <p class="u-mb10">Your nodeapp folder already has files uploaded to it. The installer will overwrite your files and/or the installation might fail.</p>
                                <p>Please make sure ~/web/' . $domain . '/nodeapp is empty or an empty subdirectory is specified!</p>
                            </div>
                        </div>';
                }
            }
            $xpath = $hcpp->insert_html( $xpath, '/html/head', $style );
            $this->insert_after_heading( $xpath, $notice );
            return $xpath;
        }

        /**
         * Insert notice HTML right after the page heading (or at the top of the form).
         */
        private function insert_after_heading( $xpath, $html ) {
            global $hcpp;
            $headings = $xpath->query( '//div[contains(@class, "form-container")]/h1' );
            if ( $headings->length == 0 ) {
                return $hcpp->insert_html( $xpath, '//div[contains(@class, "form-container")]', $html, true );
            }
            $temp = new DOMDocument();
            libxml_use_internal_errors( true );
            $temp->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
            libxml_clear_errors();

            $anchor = $headings->item( 0 );
            $parent = $anchor->parentNode;
            foreach ( $temp->documentElement->childNodes as $child ) {
                $parent->insertBefore( $xpath->document->importNode( $child, true ), $anchor->nextSibling );
            }
            return $xpath;
        }

        /**
         * Install, uninstall, or setup VitePress with the given options
         * This can be invoked from the command line v-invoke-plugin and
         * is used by the webapp installer.
         */
        public function hcpp_invoke_plugin( $args ) {
            if ( ! is_array( $args ) || count( $args ) < 1 ) return $args;
            global $hcpp;

            // Install VitePress on supported NodeJS versions
            if ( $args[0] == 'vitepress_install' ) {

                // Get list of installed and supported NodeJS versions
                $versions = $hcpp->nodeapp->get_versions();
                $majors = [];

                foreach( $versions as $ver ) {
                    $major = $hcpp->getLeftMost( $ver['installed'], '.' );

                    // Check for supported version
                    if ( in_array( $major, $this->supported, true ) ) {
                        $cmd = 'nvm use ' . $major . ' && echo "~" && npm show vitepress version --no-color && ';
                        $cmd .= 'npm list -g vitepress --depth=0 --no-color';
                        $parse  = $hcpp->runuser( '', $cmd );
                        $latest_pkg = trim( $hcpp->delLeftMost( $parse, '~' ) );
                        $latest_pkg = $hcpp->getLeftMost( $latest_pkg, "\n" );
                        $current_pkg = trim( $hcpp->delLeftMost( $parse . '@', '@' ) );
                        $current_pkg = $hcpp->getLeftMost( $current_pkg, "\n" );
                        $hcpp->log( "VitePress on v$major: $current_pkg vs $latest_pkg" );

                        // Check if vitepress is missing or outdated
                        if ( $latest_pkg != '' && $current_pkg !== $latest_pkg ) {
                            $majors[] = $major;
                        }
                    }
                }

                // Install VitePress on supported NodeJS versions
                if ( count( $majors ) > 0 ) {
                    $hcpp->nodeapp->do_maintenance( function( $stopped ) use ( $hcpp, $majors ) {
                        foreach( $majors as $major ) {
                            // Note: npm 12 rejects legacy flags like --no-interactive and --unsafe-perm
                            $cmd = "nvm use $major && npm install -g vitepress@latest --no-audit --no-fund";
                            $hcpp->runuser( '', $cmd );
                        }
                    }, $majors );
                }
            }
            
            // Uninstall VitePress on supported NodeJS versions
            if ( $args[0] == 'vitepress_uninstall' ) {

                // Get list of installed and supported NodeJS versions
                $versions = $hcpp->nodeapp->get_versions();
                $majors = [];
                foreach( $versions as $ver ) {
                    $major = $hcpp->getLeftMost( $ver['installed'], '.' );
                    if ( in_array( $major, $this->supported, true ) ) {
                        $majors[] = $major;
                    }
                }

                // Uninstall VitePress on supported NodeJS versions
                if ( count( $majors ) > 0 ) {
                    $hcpp->nodeapp->do_maintenance( function( $stopped ) use ( $hcpp, $majors ) {
                        foreach( $majors as $major ) {
                            $cmd = "nvm use $major && npm uninstall -g vitepress";
                            $hcpp->runuser( '', $cmd );
                        }
                    }, $majors );
                }
            }

            // Setup VitePress with the supported NodeJS on the given domain 
            if ( $args[0] == 'vitepress_setup' ) {
                try {
                    $options = json_decode( isset( $args[1] ) ? $args[1] : '', true );
                    if ( ! is_array( $options ) ) throw new Exception( 'Invalid setup options.' );
                    $hcpp->log( $options );

                    $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', isset( $options['user'] ) ? $options['user'] : '' );
                    $domain = preg_replace( '/[^a-zA-Z0-9.-]/', '', isset( $options['domain'] ) ? $options['domain'] : '' );
                    if ( $user == '' || $domain == '' || ! is_dir( "/home/$user/web/$domain" ) ) {
                        throw new Exception( 'Unknown user or domain.' );
                    }

                    // NodeJS major, accepting "22", "v22" or legacy "v22: LTS Jod"
                    $nodejs_version = trim( isset( $options['nodeJS_version'] ) ? $options['nodeJS_version'] : '' );
                    if ( preg_match( '/^v?(\d+)/', $nodejs_version, $matches ) ) $nodejs_version = $matches[1];
                    if ( ! in_array( $nodejs_version, $this->supported, true ) ) {
                        throw new Exception( 'Unsupported NodeJS version: ' . $nodejs_version );
                    }
                    $nodes = glob( "/opt/nvm/versions/node/v$nodejs_version.*", GLOB_ONLYDIR );
                    if ( empty( $nodes ) ) {
                        throw new Exception( "NodeJS v$nodejs_version is not installed." );
                    }
                    usort( $nodes, 'version_compare' );
                    $node_version = basename( end( $nodes ) );

                    // Install directory, relative to the nodeapp folder, without path traversal
                    $subfolder = trim( isset( $options['vitepress_folder'] ) ? $options['vitepress_folder'] : '', " \t\n\r\0\x0B/" );
                    if ( $subfolder != '' && ( ! preg_match( '#^[a-zA-Z0-9._/-]+$#', $subfolder ) || preg_match( '#(^|/)\.{1,2}(/|$)#', $subfolder ) ) ) {
                        throw new Exception( 'Invalid install directory.' );
                    }
                    $nodeapp_folder = "/home/$user/web/$domain/nodeapp";
                    $vitepress_folder = $subfolder == '' ? $nodeapp_folder : $nodeapp_folder . '/' . $subfolder;
                    $vitepress_root = $subfolder == '' ? '/' : '/' . $subfolder . '/';

                    // Create parent nodeapp folder first this way to avoid CLI permissions issues
                    if ( ! is_dir( $nodeapp_folder ) ) {
                        mkdir( $nodeapp_folder, 0755, true );
                        chown( $nodeapp_folder, $user );
                        chgrp( $nodeapp_folder, $user );
                    }
                    if ( ! is_dir( $vitepress_folder ) ) {
                        $hcpp->runuser( $user, 'mkdir -p ' . escapeshellarg( $vitepress_folder ) );
                    }

                    // Copy over nodeapp files
                    $hcpp->copy_folder( __DIR__ . '/nodeapp', $vitepress_folder, $user );
                    chmod( $nodeapp_folder, 0755 );

                    // Update the .nvmrc file
                    file_put_contents( $vitepress_folder . '/.nvmrc', $node_version );

                    // Update config.mjs base
                    $config_file = $vitepress_folder . '/docs/.vitepress/config.mjs';
                    if ( ! file_exists( $config_file ) ) throw new Exception( 'VitePress config.mjs is missing.' );
                    $config_mjs = file_get_contents( $config_file );
                    $config_mjs = str_replace( '%base%', $vitepress_root, $config_mjs );
                    file_put_contents( $config_file, $config_mjs );

                    // Cleanup, allocate ports, prepare nginx and start services
                    $hcpp->nodeapp->shutdown_apps( $nodeapp_folder );
                    $hcpp->nodeapp->allocate_ports( $nodeapp_folder );

                    // Update proxy and restart nginx
                    if ( $nodeapp_folder == $vitepress_folder ) {
                        $domain_info = $hcpp->run( "v-list-web-domain " . escapeshellarg( $user ) . " " . escapeshellarg( $domain ) . " json" );
                        $ext = isset( $domain_info[$domain]['PROXY_EXT'] ) ? $domain_info[$domain]['PROXY_EXT'] : '';
                        $ext = str_replace( ' ', ',', $ext );
                        $hcpp->run( "v-change-web-domain-proxy-tpl " . escapeshellarg( $user ) . " " . escapeshellarg( $domain ) . " 'NodeApp' " . escapeshellarg( $ext ) . " 'no'" );
                    } else {
                        $hcpp->nodeapp->generate_nginx_files( $nodeapp_folder );
                        $hcpp->nodeapp->startup_apps( $nodeapp_folder );
                    }
                    $hcpp->run( "v-restart-proxy" );
                    echo 'OK: VitePress installed at ' . $vitepress_folder . ' using ' . $node_version;
                } catch ( \Throwable $e ) {
                    echo 'ERROR: ' . $e->getMessage();
                }
            }

            return $args;
        }       
               
        /**
         * Update the nginx configuration for .vitepress
         */
        public function update_nginx( $file ) {
            global $hcpp;
            if ( ! file_exists( $file ) ) {
                $hcpp->log( "Could not find $file for VitePress" );
                return;
            }
            $contents = file_get_contents( $file );
            $old = 'location ~ /\.(?!well-known\/|file) {';
            if ( strpos( $contents, $old ) === false ) {
                // Already updated or unexpected template
                return;
            }
            $contents = str_replace(
                $old,
                'location ~ /\.(?!well-known\/|file|vitepress) {',
                $contents
            );
            file_put_contents( $file, $contents );
            $hcpp->log( "Modified $file for VitePress" );
        }

        /**
         * Whether the given conf folder serves a VitePress app
         */
        private function is_vitepress_domain( $folder ) {
            if ( ! file_exists( $folder . '/nginx.conf_nodeapp' ) ) return false;
            $content = file_get_contents( $folder . '/nginx.conf_nodeapp' );
            return strpos( $content, ':$vitepress_port;' ) !== false;
        }

        /**
         * Allow dotfile paths under .vitepress in the nginx configs of a VitePress domain
         */
        private function apply_nginx_fix( $folder ) {
            if ( ! $this->is_vitepress_domain( $folder ) ) return;
            $this->update_nginx( $folder . '/nginx.conf' );
            $this->update_nginx( $folder . '/nginx.ssl.conf' );
        }

        /** 
         * Update the nginx configuration for .vitepress
         */
        public function nodeapp_nginx_confs_written( $folders ) {
            if ( is_array( $folders ) ) {
                foreach ( $folders as $folder ) {
                    $this->apply_nginx_fix( $folder );
                }
            }
            return $folders;
        }

        /**
         * Track domain rebuilds so the nginx dotfile fix can be re-applied afterwards
         */
        public function v_rebuild_web_domain( $args ) {
            if ( isset( $args[0] ) && isset( $args[1] ) ) {
                $this->pending_rebuild = [ $args[0], $args[1] ];
            }
            return $args;
        }

        /**
         * Re-apply the nginx dotfile fix after v-rebuild-web-domain regenerated nginx.conf
         */
        public function v_rebuild_web_domain_output( $output ) {
            if ( $this->pending_rebuild ) {
                list( $user, $domain ) = $this->pending_rebuild;
                $this->pending_rebuild = null;
                $this->apply_nginx_fix( "/home/$user/conf/web/$domain" );
            }
            return $output;
        }

        /**
         * Stop and delete the VitePress PM2 app when its domain is deleted.
         * (nodeapp's shutdown_apps still parses the old "app-domain" naming, so
         * apps named "vitepress | domain" would otherwise be left behind.)
         */
        public function v_delete_web_domain_backend( $args ) {
            global $hcpp;
            if ( ! isset( $args[0] ) || ! isset( $args[1] ) ) return $args;
            $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $args[0] );
            $domain = preg_replace( '/[^a-zA-Z0-9.-]/', '', $args[1] );
            if ( $user == '' || $domain == '' ) return $args;
            if ( ! is_dir( "/home/$user/web/$domain/nodeapp" ) ) return $args;
            if ( ! $this->is_vitepress_domain( "/home/$user/conf/web/$domain" ) ) return $args;
            $cmd = "pm2 delete 'vitepress | $domain' > /dev/null 2>&1; pm2 save --force > /dev/null 2>&1";
            $hcpp->runuser( $user, $cmd );
            return $args;
        }

        /**
         * Check daily for VitePress updates and install them.
         */
        public function nodeapp_autoupdate() {
            global $hcpp;
            $hcpp->run( 'v-invoke-plugin vitepress_install' );
        }
    }
    global $hcpp;
    $hcpp->register_plugin( VitePress::class );
}
