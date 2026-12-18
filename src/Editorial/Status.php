<?php
declare(strict_types=1);

namespace BlogSite\Editorial;

enum Status: string
{
    case Draft = 'DRAFT';
    case InReview = 'IN_REVIEW';
    case Approved = 'APPROVED';
    case Published = 'PUBLISHED';
    case Archived = 'ARCHIVED';
}
