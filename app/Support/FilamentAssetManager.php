<?php

namespace App\Support;

use Filament\Support\Assets\Asset;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;

class FilamentAssetManager extends AssetManager
{
    /**
     * Normalize sticky-columns asset IDs so public filenames do not depend on
     * vendor filemtime() values across build and runtime containers.
     *
     * @param  array<Asset>  $assets
     */
    public function register(array $assets, string $package = 'app'): void
    {
        if ($package === 'zeeshantariq/filament-sticky-columns') {
            $assets = array_map(function (Asset $asset): Asset {
                if (! str_starts_with($asset->getId(), 'filament-sticky-columns-')) {
                    return $asset;
                }

                if ($asset instanceof Css) {
                    return Css::make('filament-sticky-columns', $asset->getPath())
                        ->loadedOnRequest($asset->isLoadedOnRequest());
                }

                if ($asset instanceof Js) {
                    return Js::make('filament-sticky-columns', $asset->getPath())
                        ->loadedOnRequest($asset->isLoadedOnRequest())
                        ->async($asset->isAsync())
                        ->defer($asset->isDeferred())
                        ->core($asset->isCore())
                        ->navigateOnce($asset->isNavigateOnce())
                        ->module($asset->isModule())
                        ->extraAttributes($asset->getExtraAttributes());
                }

                return $asset;
            }, $assets);
        }

        parent::register($assets, $package);
    }
}
