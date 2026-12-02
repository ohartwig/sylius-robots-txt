<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusRobotsTxt\Generator;

use Koh\SyliusAgentContracts\Context\AgentContext;
use Koh\SyliusRobotsTxt\Model\ContentSignal;
use Koh\SyliusRobotsTxt\Model\UserAgentGroup;

/**
 * Renders robots.txt for one channel.
 *
 * The AI crawler groups are emitted explicitly rather than folded into the
 * wildcard group: a scanner (and, more to the point, several of the crawlers)
 * only honours a policy that names the product token. A single `User-agent: *`
 * block is not read as a statement about GPTBot.
 */
final class RobotsTxtGenerator
{
    /**
     * The tokens worth naming, as of 2026-07. Deliberately a default rather than
     * a hard-coded list — the set churns and operators need to extend it without
     * waiting for a release.
     *
     * @var list<string>
     */
    public const DEFAULT_AI_CRAWLERS = [
        'GPTBot',
        'OAI-SearchBot',
        'ChatGPT-User',
        'ClaudeBot',
        'Claude-Web',
        'anthropic-ai',
        'Google-Extended',
        'Applebot-Extended',
        'Amazonbot',
        'Bytespider',
        'CCBot',
        'PerplexityBot',
        'meta-externalagent',
    ];

    /**
     * Tokens whose operators document model training as their only use
     * (read 2026-12-02). Training tokens with a second use that answers
     * people - Google-Extended (Gemini grounding), meta-externalagent (also
     * indexing), Amazonbot (also answers in Amazon products) - are not in it:
     * shutting them out would also take the shop out of those answers.
     *
     * @var list<string>
     */
    public const DEFAULT_TRAINING_CRAWLERS = [
        'GPTBot',
        'ClaudeBot',
        'Applebot-Extended',
        'MistralAI-Training',
        'CCBot',
    ];

    /**
     * @param list<string> $aiCrawlers
     * @param list<string> $trainingCrawlers
     * @param list<string> $defaultDisallow
     * @param list<string> $aiDisallow
     * @param list<string> $sitemaps      absolute URLs or channel-relative paths
     * @param list<string> $agentmaps     ARD entry sources, absolute URLs or channel-relative paths
     */
    public function __construct(
        private readonly array $aiCrawlers = self::DEFAULT_AI_CRAWLERS,
        private readonly array $defaultDisallow = [],
        private readonly array $aiDisallow = [],
        private readonly bool $aiCrawlersAllowed = true,
        private readonly ?ContentSignal $contentSignal = null,
        private readonly array $sitemaps = ['/sitemap.xml'],
        private readonly string $extra = '',
        private readonly array $agentmaps = [],
        private readonly bool $blockTraining = false,
        private readonly array $trainingCrawlers = self::DEFAULT_TRAINING_CRAWLERS,
    ) {
    }

    public function generate(AgentContext $context): string
    {
        $records = [];

        foreach ($this->groups() as $group) {
            $records[] = $group->toRecord();
        }

        $body = implode("\n\n", $records);

        // Sitemap is a non-group directive: it belongs at the end, outside any
        // User-agent record, and must be an absolute URL per the protocol.
        $sitemapLines = [];
        foreach ($this->sitemaps as $sitemap) {
            $sitemapLines[] = 'Sitemap: '.(str_starts_with($sitemap, 'http') ? $sitemap : $context->url($sitemap));
        }

        // Agentmap (ARD §5.1) is non-group like Sitemap and points at an
        // agent-entry manifest the same way Sitemap points at a URL list.
        foreach ($this->agentmaps as $agentmap) {
            $sitemapLines[] = 'Agentmap: '.(str_starts_with($agentmap, 'http') ? $agentmap : $context->url($agentmap));
        }

        if ([] !== $sitemapLines) {
            $body .= "\n\n".implode("\n", $sitemapLines);
        }

        if ('' !== trim($this->extra)) {
            $body .= "\n\n".trim($this->extra);
        }

        return $body."\n";
    }

    /** @return list<UserAgentGroup> */
    public function groups(): array
    {
        $signal = $this->contentSignal ?? new ContentSignal();

        $groups = [new UserAgentGroup(
            userAgents: ['*'],
            allow: ['/'],
            disallow: $this->defaultDisallow,
            contentSignal: $signal->toDirective(),
        )];

        $training = $this->blockTraining ? $this->trainingCrawlers : [];
        $named = array_values(array_diff($this->aiCrawlers, $training));

        if ([] !== $named) {
            // A crawler that finds its own group ignores `*` entirely, so the
            // paths hidden from every crawler have to be repeated here, or
            // the named crawlers would be the only ones allowed into them.
            $groups[] = new UserAgentGroup(
                userAgents: $named,
                allow: $this->aiCrawlersAllowed ? ['/'] : [],
                disallow: $this->aiCrawlersAllowed
                    ? array_values(array_unique([...$this->defaultDisallow, ...$this->aiDisallow]))
                    : ['/'],
                contentSignal: $signal->toDirective(),
                comment: "AI crawlers, named explicitly.\nA wildcard group is not read as a policy for these agents.",
            );
        }

        if ([] !== $training) {
            $groups[] = new UserAgentGroup(
                userAgents: $training,
                disallow: ['/'],
                contentSignal: $signal->toDirective(),
                comment: 'Crawlers used only for model training.',
            );
        }

        return $groups;
    }
}
