<?php

namespace App\Commands;

use App\Common\RequestHelper;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Throwable;

class Sync extends BaseCommand
{
    protected $signature = 'sync';
    protected $description = 'Sync container registries based on configuration';

    private ?string $DESTINATION_REGISTRY;
    private array $IMAGES = [
        'docker.io library/alpine latest [VERSION]',
        'docker.io library/fedora latest 45',
        'docker.io library/mariadb lts [VERSION]',
        // Redis reported that an attacker used a stolen access key to read stored credentials
        // https://redis.io/blog/security-incident-redis-development-systems-122026/
        // 'docker.io library/redis latest [VERSION]',
        'docker.io library/postgres latest [VERSION]',
        'docker.io dpage/pgadmin4 latest [VERSION]',
        'docker.io openlistteam/openlist beta',
        'docker.io openlistteam/openlist latest [VERSION]',
        'docker.io adguard/adguardhome latest [VERSION]',
        'docker.io vaultwarden/server latest [VERSION]',
    ];

    public function handle(): int
    {
        $this->DESTINATION_REGISTRY = env('REGISTRY_URL');
        $check = $this->checkURL($this->DESTINATION_REGISTRY);
        if (!$check) {
            $this->ansiError('Registry URL check failed');
            return self::FAILURE;
        }
        $this->fetchImages();
        foreach ($this->IMAGES as $image) {
            echo str_repeat('=', 64) . "\n";
            $D = explode(' ', $image);
            switch (count($D)) {
                case 3:
                    [$REGISTRY, $IMAGE_NAME, $IMAGE_TAG] = $D;
                    $this->syncImageTag($REGISTRY, $IMAGE_NAME, $IMAGE_TAG);
                    break;
                case 4:
                    [$REGISTRY, $IMAGE_NAME, $IMAGE_TAG, $IMAGE_VERSION] = $D;
                    if ($this->checkImage($REGISTRY, $IMAGE_NAME, $IMAGE_TAG, $IMAGE_VERSION)) {
                        if ($IMAGE_TAG !== 'latest') {
                            $this->syncImageTag($REGISTRY, $IMAGE_NAME, $IMAGE_TAG);
                        }
                        $this->syncImageTag($REGISTRY, $IMAGE_NAME, $IMAGE_VERSION);
                    } else {
                        $this->ansiError("Failed to sync $IMAGE_NAME");
                    }
                    break;
                default:
                    $this->ansiError("Invalid image configuration: $image");
                    echo str_repeat('=', 64) . "\n";
                    return self::INVALID;
            }
            echo str_repeat('=', 64) . "\n";
        }
        $start = Carbon::createFromFormat('U.u', LARAVEL_START)->setTimezone('Etc/GMT-8');
        $end = Carbon::now()->setTimezone('Etc/GMT-8');
        $duration = $start->diffInMilliseconds($end);
        $this->ansiInfo("Job completed, duration: $duration ms.");
        $this->pushNotification("Total duration: $duration ms.");
        $this->sendNotification();
        return self::SUCCESS;
    }

    private function skopeo(string $args): ProcessResult
    {
        echo "> skopeo --insecure-policy $args\n";
        $args = explode(' ', "skopeo --insecure-policy $args");
        try {
            $command = Process::newPendingProcess()->timeout(300);
            $result = $command->run($args, function (string $type, string $buffer) use ($args) {
                if ($args[2] == 'copy') {
                    if ($type === 'stdout') {
                        fwrite(STDOUT, $buffer);
                    } else {
                        fwrite(STDERR, $buffer);
                    }
                }
            });
        } catch (Throwable $e) {
            $this->ansiError('Error executing skopeo command: ' . $e->getMessage());
            return Process::run('exit 1');
        }
        return $result;
    }

    private function checkURL(?string $url): bool
    {
        if (empty($url)) {
            $this->ansiError('Registry URL is not set.');
            return false;
        }
        try {
            $resp = RequestHelper::getInstance(10, 30)->get("https://$url/v2/_catalog");
            $statusCode = $resp->status();
            if ($statusCode != 200) {
                return false;
            } else {
                return true;
            }
        } catch (Throwable) {
            return false;
        }
    }

    private function sortTags(array $tags): array
    {
        foreach ($tags as $id => $tag) {
            if (!preg_match('/^v?[0-9]+(\.[0-9]+){0,2}$/', $tag)) {
                unset($tags[$id]);
            }
        }
        $tags = array_values($tags);
        usort($tags, function ($a, $b) {
            $aVersion = implode('.', array_pad(explode('.', ltrim($a, 'v')), 3, '0'));
            $bVersion = implode('.', array_pad(explode('.', ltrim($b, 'v')), 3, '0'));
            return version_compare($bVersion, $aVersion)
                ?: substr_count($b, '.') <=> substr_count($a, '.');
        });
        return $tags;
    }

    private function getDigestOf(string $REGISTRY, string $IMAGE_NAME, string $IMAGE_TAG): string
    {
        $result = $this->skopeo("inspect --no-tags --override-arch amd64 --override-os linux docker://$REGISTRY/$IMAGE_NAME:$IMAGE_TAG");
        if ($result->successful()) {
            return json_decode($result->output(), true)['Digest'] ?? '';
        } else {
            $this->ansiError("Failed to fetch digest for $IMAGE_NAME:$IMAGE_TAG from $REGISTRY.");
            return '';
        }
    }

    private function getVerionOf(string $REGISTRY, string $IMAGE_NAME, string $IMAGE_TAG): string
    {
        $this->ansiInfo("Determining version for $IMAGE_NAME with tag $IMAGE_TAG...");
        if ($IMAGE_TAG !== 'latest') {
            $targetDigest = $this->getDigestOf($REGISTRY, $IMAGE_NAME, $IMAGE_TAG);
            if (empty($targetDigest)) {
                $this->ansiError("Could not determine digest for $IMAGE_NAME with tag $IMAGE_TAG.");
                return '';
            }
            $this->ansiInfo("Target digest for $IMAGE_NAME:$IMAGE_TAG is $targetDigest");
        }
        $this->ansiInfo("Fetching all tags for $IMAGE_NAME from $REGISTRY...");
        $IMAGE_ALL_TAGS = $this->skopeo("list-tags docker://$REGISTRY/$IMAGE_NAME");
        if ($IMAGE_ALL_TAGS->successful()) {
            $tagsJson = $IMAGE_ALL_TAGS->output();
            $tags = json_decode($tagsJson, true)['Tags'] ?? [];
            $tags = $this->sortTags($tags);
            foreach ($tags as $tag) {
                if (basename($IMAGE_NAME) === 'alpine' && preg_match('/^\d{6,}$/', $tag)) {
                    continue;
                }

                if ($IMAGE_TAG === 'latest') {
                    if (str_contains($tag, '.')) {
                        return $tag;
                    }
                    continue;
                }

                $digest = $this->getDigestOf($REGISTRY, $IMAGE_NAME, $tag);
                if ($digest === $targetDigest) {
                    return $tag;
                }
            }
        } else {
            $this->ansiError("Failed to fetch tags for $IMAGE_NAME from $REGISTRY.");
        }
        return '';
    }

    private function fetchImages(): void
    {
        foreach ($this->IMAGES as $id => &$image) {
            if (str_contains($image, '[VERSION]')) {
                $D = explode(' ', $image);
                [$REGISTRY, $IMAGE_NAME, $IMAGE_TAG,] = $D;
                $IMAGE_VERSION = $this->getVerionOf($REGISTRY, $IMAGE_NAME, $IMAGE_TAG);
                if (empty($IMAGE_VERSION)) {
                    $this->ansiError("Could not determine version for $IMAGE_NAME with tag $IMAGE_TAG.");
                    unset($this->IMAGES[$id]);
                    continue;
                }
                if ($IMAGE_TAG === 'latest') {
                    $image = "$REGISTRY $IMAGE_NAME $IMAGE_VERSION";
                } else {
                    $image = str_replace('[VERSION]', $IMAGE_VERSION, $image);
                }
            }
        }
        $this->IMAGES = array_values($this->IMAGES);
    }

    private function checkImage(string $REGISTRY, string $IMAGE_NAME, string $IMAGE_TAG, string $IMAGE_VERSION): bool
    {
        $LResult = $this->skopeo("inspect --no-tags --override-arch amd64 --override-os linux docker://$REGISTRY/$IMAGE_NAME:$IMAGE_TAG");
        if ($LResult->successful()) {
            $L = json_decode($LResult->output(), true)['Digest'];
        } else {
            $this->ansiError("Failed to fetch $IMAGE_NAME:$IMAGE_TAG.");
            $this->pushNotification("⚠️ Failed to fetch $IMAGE_NAME:$IMAGE_TAG.");
            return false;
        }
        $RResult = $this->skopeo("inspect --no-tags --override-arch amd64 --override-os linux docker://$REGISTRY/$IMAGE_NAME:$IMAGE_VERSION");
        if ($RResult->successful()) {
            $R = json_decode($RResult->output(), true)['Digest'];
        } else {
            $this->ansiError("Failed to fetch $IMAGE_NAME:$IMAGE_VERSION.");
            $this->pushNotification("⚠️ Failed to fetch $IMAGE_NAME:$IMAGE_VERSION.");
            return false;
        }
        if ($L === $R) {
            $this->ansiSuccess("$IMAGE_NAME:$IMAGE_VERSION is up to date.");
            return true;
        } else {
            $name1 = $REGISTRY === 'docker.io' ? str_replace('library/', '', "$IMAGE_NAME:$IMAGE_VERSION") : "$REGISTRY/$IMAGE_NAME:$IMAGE_VERSION";
            $name2 = $REGISTRY === 'docker.io' ? str_replace('library/', '', "$IMAGE_NAME:$IMAGE_TAG") : "$REGISTRY/$IMAGE_NAME:$IMAGE_TAG";
            $this->ansiError("$IMAGE_NAME:$IMAGE_VERSION mismatch with $IMAGE_NAME:$IMAGE_TAG.");
            $this->pushNotification("⚠️ $name1 mismatch with $name2.");
            return false;
        }
    }

    private function syncImageTag(string $REGISTRY, string $IMAGE_NAME, string $IMAGE_TAG): void
    {
        $start = Carbon::now();
        $this->ansiInfo("Syncing image: $REGISTRY/$IMAGE_NAME:$IMAGE_TAG");
        $result = $this->skopeo("copy --dest-precompute-digests --preserve-digests --retry-times 10 --override-arch amd64 --override-os linux docker://$REGISTRY/$IMAGE_NAME:$IMAGE_TAG docker://$this->DESTINATION_REGISTRY/$IMAGE_NAME:$IMAGE_TAG");
        if ($result->successful()) {
            $str = '✅';
            $this->ansiSuccess("Successfully synced image: $REGISTRY/$IMAGE_NAME:$IMAGE_TAG");
        } else {
            $str = '❌';
            $this->ansiError("Failed to sync image: $REGISTRY/$IMAGE_NAME:$IMAGE_TAG");
        }
        $end = Carbon::now();
        $duration = $start->diffInMilliseconds($end);
        $this->echo("Sync completed, duration: $duration ms");
        $name = $REGISTRY === 'docker.io' ? str_replace('library/', '', "$IMAGE_NAME:$IMAGE_TAG") : "$REGISTRY/$IMAGE_NAME:$IMAGE_TAG";
        $this->pushNotification("$str $name => $duration ms.");
    }
}
