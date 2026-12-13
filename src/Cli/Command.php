<?php

declare(strict_types=1);

namespace IndianOpinion\PostEmbeddings\Cli;

use IndianOpinion\PostEmbeddings\Plugin;

/**
 * The `wp post-embeddings` command. WP-CLI reads its help from __invoke.
 */
final class Command
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    /**
     * Manage post embeddings: backfill, drain, status, rebuild, verify, related,
     * search, retry, resume, prune, kill.
     *
     * ## OPTIONS
     *
     * <command>
     * : backfill, drain, status, rebuild, verify, related, search, retry, resume, prune or kill.
     *
     * [<args>...]
     * : The subcommand's arguments, such as a post ID for related or on|off for kill.
     *
     * [--<field>=<value>]
     * : The subcommand's options, listed under SUBCOMMANDS. Unknown options are refused.
     *
     * ## SUBCOMMANDS
     *
     *     wp post-embeddings backfill --cap=<n> [--post-type=<a,b>] [--order=newest|oldest] [--since=<YYYY-MM-DD>] [--batch=<n>] [--dry-run] [--resume] [--yes]
     *     wp post-embeddings drain
     *     wp post-embeddings status [--format=table|json]
     *     wp post-embeddings rebuild
     *     wp post-embeddings verify
     *     wp post-embeddings related <post_id> [--count=<n>]
     *     wp post-embeddings search <text>... [--count=<n>]
     *     wp post-embeddings retry --errors
     *     wp post-embeddings resume
     *     wp post-embeddings prune --model=<key> [--yes]
     *     wp post-embeddings kill on|off
     *
     * An option or argument a subcommand does not take is refused with exit
     * code 1 before anything runs.
     *
     * ## EXAMPLES
     *
     *     wp post-embeddings backfill --cap=200 --dry-run
     *     wp post-embeddings backfill --cap=200 --yes
     *     wp post-embeddings status
     *     wp post-embeddings related 123
     *
     * @param list<string> $args
     * @param array<string, mixed> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        $command = array_shift($args) ?? '';
        $runner = new Runner(
            $this->plugin,
            static function (string $line): void {
                \WP_CLI::line($line);
            },
            static function (string $question): bool {
                fwrite(STDOUT, $question . ' [y/n] ');
                $answer = fgets(STDIN);

                return is_string($answer) && strtolower(trim($answer)) === 'y';
            }
        );
        \WP_CLI::halt($runner->run($command, array_values($args), $assoc));
    }
}
