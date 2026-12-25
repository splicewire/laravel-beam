<?php

namespace Splicewire\Beam\Testing;

use InvalidArgumentException;

/**
 * The screenshot handle a {@see flow()} call returns: the committed-baseline basename for this flow, role
 * and width (browser-journeys 10). A shipped browser test passes the page to `->capture($page)`, which takes
 * the screenshot and records where it came from; `->name()` is the bare filename for a test that calls
 * pest-plugin-browser's `screenshot(filename:)` itself. Writing a committed baseline under
 * `tests/Browser/baselines` is ticket 17's record command, and an ordinary run's capture lands in the
 * gitignored `tests/Browser/Screenshots`, which pest-plugin-browser empties at the start of every run
 * (browser-journeys 35).
 *
 * When the flow names a {@see Checkpoint} and the test a role, it also carries the established
 * {@see CheckpointSubject}; the test enters with `visit($flow->signIn())` (browser-journeys 16).
 */
final readonly class FlowScreenshot
{
    /**
     * @param  FlowResultData|null  $entry  the `entered` row {@see FlowRun::record()} wrote for this test; a
     *                                      `captured` row copies its flow, role, package, file and test
     * @param  CheckpointSubject|null  $subject  the subject the flow's checkpoint established (browser-journeys 16)
     */
    public function __construct(
        public string $name,
        public ?FlowResultData $entry = null,
        public ?CheckpointSubject $subject = null,
    ) {}

    /** The subject's signed sign-in URL. Throws when the flow established no subject (no checkpoint, or no role). */
    public function signIn(): string
    {
        if ($this->subject === null) {
            throw new \LogicException(
                "flow '{$this->name}' established no checkpoint subject: name a checkpoint on its declaration and pass a role to flow()."
            );
        }

        return $this->subject->signInUrl;
    }

    /**
     * The capture filename, `<flow key>[--<role>]@<width>.png`.
     *
     * The `.png` extension is explicit: a flow key carries dots (e.g. `readings.offering`), and
     * pest-plugin-browser's `screenshot(filename:)` only appends `.png` when the filename has no
     * extension — it reads the text after the key's last dot as the extension and leaves the
     * capture without `.png`, so `record-baselines` (which globs `*.png`) finds no promotable
     * captures. Suffixing here makes a dotted key resolve to a real `.png` file.
     */
    public function name(): string
    {
        return str_ends_with($this->name, '.png') ? $this->name : $this->name.'.png';
    }

    /**
     * Take this flow's screenshot of `$page` and append a `captured` row naming the page's URL
     * (browser-journeys 35, finding 3), so the record command can show which page each capture came from.
     *
     * `$page` is pest-plugin-browser's page (`Webpage`, or the awaitable proxy `visit()` returns). It is
     * untyped because beam does not depend on the plugin; it must answer `screenshot(filename:)` and `url()`.
     * The page is returned so the test can keep chaining assertions.
     *
     * @template TPage of object
     *
     * @param  TPage  $page
     * @return TPage
     */
    public function capture(object $page): object
    {
        $screenshot = [$page, 'screenshot'];

        if (! is_callable($screenshot)) {
            throw new InvalidArgumentException(sprintf(
                'FlowScreenshot::capture() takes a page that answers screenshot(filename:), by a method or by __call; %s does not.',
                $page::class,
            ));
        }

        $this->take($screenshot);

        if ($this->entry !== null) {
            $url = [$page, 'url'];

            if (! is_callable($url)) {
                throw new InvalidArgumentException(sprintf(
                    'FlowScreenshot::capture() takes a page that answers url(), by a method or by __call; %s does not.',
                    $page::class,
                ));
            }

            FlowRun::appendRow(new FlowResultData(
                flow: $this->entry->flow,
                role: $this->entry->role,
                package: $this->entry->package,
                file: $this->entry->file,
                test: $this->entry->test,
                outcome: FlowOutcome::Captured,
                reason: null,
                url: (string) $url(),
                capture: $this->name(),
            ));
        }

        return $page;
    }

    /**
     * Take the screenshot under this flow's name. The callable's type is the signature of pest-plugin-browser's
     * `screenshot()`, trusted and not checked: `is_callable` proves the page can be called, not its parameters.
     *
     * @param  callable(bool $fullPage=, ?string $filename=): mixed  $screenshot
     */
    private function take(callable $screenshot): void
    {
        $screenshot(filename: $this->name());
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
