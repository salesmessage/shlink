<?php

declare(strict_types=1);

namespace ShlinkioDbTest\Shlink\Core\EventDispatcher;

use PHPUnit\Framework\Attributes\Test;
use Shlinkio\Shlink\Core\EventDispatcher\PublishingUpdatesGenerator;
use Shlinkio\Shlink\Core\ShortUrl\Entity\ShortUrl;
use Shlinkio\Shlink\Core\ShortUrl\Helper\ShortUrlStringifier;
use Shlinkio\Shlink\Core\ShortUrl\Transformer\ShortUrlDataTransformer;
use Shlinkio\Shlink\Core\Visit\Entity\ShortUrlVisitsCount;
use Shlinkio\Shlink\Core\Visit\Entity\Visit;
use Shlinkio\Shlink\Core\Visit\Model\Visitor;
use Shlinkio\Shlink\Core\Visit\Model\VisitsSummary;
use Shlinkio\Shlink\TestUtils\DbTest\DatabaseTestCase;

class PublishingUpdatesGeneratorTest extends DatabaseTestCase
{
    /**
     * The payload is built on every click, so counting the visits of the short URL there is not affordable (SWR-27183).
     * The slots have no visits behind them: the summary matches only when it comes from them.
     */
    #[Test]
    public function newVisitUpdateSumsTheVisitsCountSlots(): void
    {
        $shortUrl = ShortUrl::createFake();
        $this->getEntityManager()->persist($shortUrl);
        $this->getEntityManager()->persist(new ShortUrlVisitsCount($shortUrl, slotId: 101, count: '40'));
        $this->getEntityManager()->persist(new ShortUrlVisitsCount($shortUrl, slotId: 102, count: '2'));
        $this->getEntityManager()->persist(
            new ShortUrlVisitsCount($shortUrl, potentialBot: true, slotId: 101, count: '5'),
        );
        $visit = Visit::forValidShortUrl($shortUrl, Visitor::empty());
        $this->getEntityManager()->persist($visit);

        $this->assertSummaryInNewVisitUpdate(total: 48, nonBots: 43, visit: $visit);
    }

    #[Test]
    public function newVisitUpdateSummarizesTheTrackedVisitsOfItsShortUrlOnly(): void
    {
        $shortUrl = ShortUrl::createFake();
        $otherShortUrl = ShortUrl::createFake();
        $visit = Visit::forValidShortUrl($shortUrl, Visitor::empty());
        foreach ([$shortUrl, $otherShortUrl, $visit] as $entity) {
            $this->getEntityManager()->persist($entity);
        }
        $bot = Visitor::fromParams(userAgent: 'cf-facebook');
        $this->getEntityManager()->persist(Visit::forValidShortUrl($shortUrl, Visitor::empty()));
        $this->getEntityManager()->persist(Visit::forValidShortUrl($shortUrl, $bot));
        $this->getEntityManager()->persist(Visit::forValidShortUrl($otherShortUrl, Visitor::empty()));

        $this->assertSummaryInNewVisitUpdate(total: 3, nonBots: 2, visit: $visit);
    }

    private function assertSummaryInNewVisitUpdate(int $total, int $nonBots, Visit $visit): void
    {
        $this->getEntityManager()->flush();
        // The listeners load the visit in an entity manager of their own
        $this->getEntityManager()->clear();
        $storedVisit = $this->getEntityManager()->find(Visit::class, $visit->getId());
        self::assertNotNull($storedVisit);

        $generator = new PublishingUpdatesGenerator(new ShortUrlDataTransformer(new ShortUrlStringifier()));
        $payload = $generator->newVisitUpdate($storedVisit)->payload;

        self::assertEquals(
            VisitsSummary::fromTotalAndNonBots($total, $nonBots),
            $payload['shortUrl']['visitsSummary'] ?? null,
        );
    }
}
