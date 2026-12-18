<?php
declare(strict_types=1);

namespace BlogSite\Auth;

interface HttpClient
{
    public function get(string $url): string;

    /** @param array<string,string> $form */
    public function postForm(string $url, array $form): string;
}
