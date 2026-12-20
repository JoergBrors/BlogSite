<?php
use BlogSite\View as V;

/** Die Navigation steht in der Sidebar des Layouts (ADR-UX-001); dieses Teiltemplate meldet nur den aktiven Bereich. */
V::$shell = (string) ($active ?? 'admin');
