<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\Message;
use Mercurius\Llm\Usage;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\ModelCallStream;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Peer\Models\ChatWire;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Infrastructure\Llm\PeerChatClient;

/**
 * Every row of the two tables of edge cases has a test. This file holds the rows no other test covers whole; the map
 * says where the others are. A row is changed in the spec and here together.
 *
 * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
 * spec: brief/network.md#пограничные-случаи-связь-получатель-цепочка
 *
 * Provider and giver (short names: Srv PeerModelServerTest, PCC PeerChatClientTest, Led ModelLedgerTest, Chain
 * ModelChainTest, Prov PeerModelProvidersTest, Shr ModelSharesTest, Files CallFilesTest, Media PeerModelMediaTest,
 * Catalog ModelCatalogModuleTest, Links A2aLinksTest, Pauses ProviderPausesTest):
 * - window used up, reset known — Srv::testProviderErrorKeepsKindNotWords, PCC::testPausedPausesOneModel,
 *   Chain::testFailureAtTheHeadKeepsKindAndReset
 * - window used up, time unknown — PCC::testPausedWithoutResetWaitsWhatItWasTold, Srv::testLostSignInIsPausedOfItsKind
 * - sign-in lost, key revoked, no money — Srv::testLostSignInIsPausedOfItsKind,
 *   PCC::testNoAccessAtTheNeighbourBenchesTheModel
 * - 429 and overload — Srv::testThrottleIsNotAPause, PCC::testThrottleIsRepeatedAsUsual
 * - model removed or outside the plan — PCC::testModelOutsidePlanAtTheNeighbourIsBenched, PCC::testNoGrantRefreshes,
 *   Catalog::testChangedSetOfModelsIsTold
 * - refusal by content — here: testRefusalByContentPassesThrough
 * - request larger than the window — Srv::testTooLongRequestKeepsItsKind, PCC::testTooLongRequestIsContextLength
 * - provider stream broken mid-answer — Srv::testBrokenStreamChargesWhatWasCounted, PCC::testLinkDownIsNetworkError
 * - answer cut by the ceiling — here: testAnswerCutByTheCeilingPassesThrough
 * - MCP off or down — Shr::testUnconnectedProviderGivesNothing, ProviderRegistryTest::testChangesAreToldOnce
 * - giver restarted mid-call — Srv::testRepeatAfterRestartIsLost, Led::testSweepReleasesStale,
 *   Prov::testUnlinkSuspendsAndRelinkRestores
 * - pause of a provider or a model at the giver — Srv::testPausedProviderIsNotCalled
 * - grant, admission or key revoked mid-call — Srv::testTakenGrantStopsItsCallsOnly,
 *   Srv::testRevokedMidStreamChargesWhatWasCounted, Links::testLeavingNeighbourStopsItsCalls
 * - limit used up before the call — Led::testTokensLimitRefusesWithNextPeriod, PCC::testLimitPausesWholeProvider
 * - limit used up mid-stream — Srv::testLimitMidStreamIsFinished
 * - two calls at the edge of a limit — PostgresPeerModelShareRepositoryTest::testTwoReservesAtTheEdge
 * - another role, a role lost the model — Srv::testRoleOrCatalogChangeTellsButLetsCallsFinish,
 *   Shr::testRoleGrantReachesNewMember
 * - alias changed or removed — Shr::testAliasHidesTheRef, Srv::testAliasSetMidCallLetsItFinish,
 *   Srv::testUnknownModelUnderAlias (the former name answers no_grant: the receiver reads its list again)
 * - provider given whole, a model left its catalog — Catalog::testChangedSetOfModelsIsTold,
 *   Prov::testChangedRereadsList
 * - border of a period — Led::testNewPeriodLeavesOldReserve, Led::testWeekAndMonthBoundaries; here:
 *   testLimitPauseLiftsAtTheNextPeriod
 *
 * Connection, receiver, chain (A2aM A2aModelsTest, MC packages/peer ModelCallTest, SL packages/peer SingleLinkTest,
 * Keys AgentKeysTest, Wire ChatWireTest, Spend ModelSpendTest, Adm PeerModelAdminTest, PeerMedia PeerMediaTest):
 * - WebSocket broken — Srv::testClosedLinkStopsProvider, A2aM::testAClosedConnectionStopsTheCall,
 *   PCC::testLinkDownIsNetworkError
 * - reconnection — Prov::testUnlinkSuspendsAndRelinkRestores, Links::testModelsOfANeighbourOverTheConnectionItOpened
 * - repeat with the same key — Srv::testRepeatJoinsRunningCall, Srv::testRepeatGetsKeptResult,
 *   Media::testFilmRepeatDoesNotStartSecond
 * - neighbour changed its transport — Keys::testANeighbourThatMovedToWebsocketIsFollowedByItsCard
 * - HTTP or proxy timeout mid-stream — MC::testSilenceEndsTheCall, MC::testAliveProlongs,
 *   Srv::testAliveWhileTheModelThinks
 * - request or file over the limit — MC::testTooLargeIsRefusedLocally, MC::testFileGoesInPartsAndBack
 * - file within the limit, not taken — Files::testNoDiskSpace, Files::testFreeSpaceCountsTheUnfinished,
 *   Files::testFewOpenFilesPerParticipant, Media::testTextCallTakesAFewFilesOnly, PeerMedia::testResultFileIsBounded
 * - file transfer broken — Files::testBrokenTransferIsDiscarded, Files::testIdleUnfinishedFileIsSwept
 * - second connection while one lives — Links::testSecondDialIsRefused, Links::testRefusalProbesTheOldLink,
 *   SL::testProbeTellsALiveConnectionFromADeadOne
 * - result file not taken — Files::testUnclaimedResultLivesAnHour
 * - cancel at the receiver — Chain::testCancelClimbsTheChain, MC::testCancellationSendsCancel,
 *   PCC::testCancellationReachesNeighbour
 * - receiver restarted mid-video — Media::testFilmOutlivesTheConnection
 * - neighbour removed or renamed — Prov::testRemovedPeerDropsProvider, Links::testRemovedNeighbourTakesItsProvider,
 *   PeerRenameTest::testRenameRewritesLists
 * - neighbour came with another key — Keys::testACardWithAnotherKeyIsNotTakenOnRefresh, Srv::testNoGrant
 * - catalog of a neighbour changed — Prov::testChangedRereadsList, Prov::testHttpNeighbourIsPolled
 * - spend of a neighbour missing or unreadable — PCC::testUnreadableUsageIsCountedHere,
 *   Spend::testUnreadableRemoteUsageIsMarked
 * - failure, pause, revoke, limit anywhere in a chain — Chain::testFailureAtTheHeadKeepsKindAndReset,
 *   Chain::testMiddleLimitAppliesToItsReceiver, Chain::testRevokeInTheMiddle
 * - loop — Srv::testLoopByFingerprint, Chain::testLoopUnderAliasIsCaughtByPath, PCC::testLoopBenchesTheModel,
 *   PCC::testServedCallPausesNothing (a forged path)
 * - middle link restarted — PCC::testLinkDownIsNetworkError (below), A2aM::testAClientThatLeavesStopsTheCall (above)
 * - spend after a failure in a chain — Chain::testCostOfTheFirstReachesTheEnd, Adm::testUsageComparesBothCounts
 * - account of a neighbour asked while it is down — Adm::testUsageWhenNeighbourIsDown,
 *   Spend::testQuotaListsNeighbourLimit
 */
final class EdgeCasesTest extends AsyncTestCase {
    private int $now = 1_000_000;

    public function testRefusalByContentPassesThrough(): void {
        $response = self::roundTrip(FinishReason::ContentFilter);

        self::assertSame(FinishReason::ContentFilter, $response->finishReason, 'as from any provider');
    }

    public function testAnswerCutByTheCeilingPassesThrough(): void {
        $response = self::roundTrip(FinishReason::Length);

        self::assertSame(FinishReason::Length, $response->finishReason);
    }

    public function testLimitPauseLiftsAtTheNextPeriod(): void {
        $pauses = new ProviderPauses(null, fn(): int => $this->now);
        $next = $this->now + 3600;
        $client = new PeerChatClient('peer-north', static function () use ($next): ModelCallStream {
            $stream = new ModelCallStream();
            $stream->fail(new ModelCallError('insufficient_credits', 'limit', null, $next, 'limit', A2a::ERR_LIMIT));
            return $stream;
        }, $pauses);
        try {
            $client->complete(new ChatRequest('peer-north:glm', [Message::user('hi')]));
            self::fail('a used-up limit is an error');
        } catch (\Mercurius\Llm\LlmException) {
            // the provider of the neighbour waits
        }
        self::assertNotNull($pauses->blocking(ModelRef::parse('peer-north:glm')));

        $this->now = $next;

        self::assertNull($pauses->blocking(ModelRef::parse('peer-north:glm')), 'the new period takes calls again');
    }

    /** An answer of a provider at the giver, across the wire, as the receiver reads it. */
    private static function roundTrip(FinishReason $finish): ChatResponse {
        $given = new ChatResponse('partial', [], $finish, new Usage(10, 5, 0, 0, 0, 0.001), 'a/b', 'g1');
        $wire = json_decode(json_encode(ChatWire::response($given, 'b', 0.001, 'key'), JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($wire);

        return ChatWire::toResponse($wire, [])['response'];
    }
}
