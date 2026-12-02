<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

interface DataBrowserInterface
{
    /**
     * @throws \Zara\Studio\Exception\UnknownTableException
     * @throws \Zara\Studio\Exception\UnknownColumnException
     * @throws \Zara\Studio\Exception\InvalidBrowseRequestException
     */
    public function browse(BrowseRequest $request): RowPage;
}
