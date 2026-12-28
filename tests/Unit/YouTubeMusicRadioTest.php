<?php

namespace App\Tests\Unit;

use App\Import\Service\YouTubeMusicSearch;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class YouTubeMusicRadioTest extends TestCase
{
    public function testReadsTheSongsOfARadio(): void
    {
        $songs = $this->similar([
            ['playlistPanelVideoRenderer' => $this->song('seed-seed-1', 'Papercut', 'Linkin Park', '3:05')],
            ['playlistPanelVideoRenderer' => $this->song('LMsBHDoC51c', 'My Way', 'Limp Bizkit', '4:33')],
            // A video, not the song of an album.
            ['playlistPanelVideoRenderer' => $this->song('LpC0SKU6O00', 'Figure.09', 'Linkin Park', '3:18', 'MUSIC_VIDEO_TYPE_OMV')],
            ['playlistPanelVideoWrapperRenderer' => ['primaryRenderer' => ['playlistPanelVideoRenderer' => $this->song('-cid1qHuy_U', 'Chop Suey!', 'System Of A Down', '3:31')]]],
            ['automixPreviewVideoRenderer' => []],
        ]);

        self::assertSame(['LMsBHDoC51c', '-cid1qHuy_U'], array_column($songs, 'id'));
        self::assertSame(['id' => 'LMsBHDoC51c', 'url' => 'https://www.youtube.com/watch?v=LMsBHDoC51c', 'title' => 'My Way', 'artist' => 'Limp Bizkit', 'duration' => 273], $songs[0]);
    }

    public function testSaysWhenTheAnswerChanged(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->similar(null);
    }

    private function similar(?array $rows): array
    {
        $tab = ['tabRenderer' => ['content' => ['musicQueueRenderer' => ['content' => ['playlistPanelRenderer' => ['contents' => $rows]]]]]];
        $answer = ['contents' => ['singleColumnMusicWatchNextResultsRenderer' => ['tabbedRenderer' => ['watchNextTabbedResultsRenderer' => ['tabs' => [$tab]]]]]];

        return (new YouTubeMusicSearch(new MockHttpClient(new JsonMockResponse($answer))))->similar('seed-seed-1');
    }

    private function song(string $id, string $title, string $artist, string $length, string $type = 'MUSIC_VIDEO_TYPE_ATV'): array
    {
        return [
            'videoId' => $id,
            'title' => ['runs' => [['text' => $title]]],
            'longBylineText' => ['runs' => [['text' => $artist], ['text' => ' • '], ['text' => 'Un album'], ['text' => ' • '], ['text' => '2000']]],
            'lengthText' => ['runs' => [['text' => $length]]],
            'navigationEndpoint' => ['watchEndpoint' => ['watchEndpointMusicSupportedConfigs' => ['watchEndpointMusicConfig' => ['musicVideoType' => $type]]]],
        ];
    }
}
