#!/bin/bash
# Runs as root in the installation container of Wings. It only writes below .tmodloader-manager.
umask 022
nonce='@NONCE@'
ids=(@IDS@)
root=/mnt/server
# The panel gives up after three hours. A download that hangs must not block the server for longer.
deadline=$((SECONDS + 9600))
work=$root/.tmodloader-manager
stage=$work/stage
if [ -L "$work" ] || [ -L "$stage" ]; then
    echo 'Refusing to follow a symbolic link'
    exit 1
fi
mkdir -p "$stage" || exit 1
# The server can write here too. A link would lead SteamCMD, which runs as root, to other files.
find "$stage" -type l -delete
rm -rf "$work/report" "$work/report.new"
: > /tmp/loaded
if [ ${#ids[@]} -gt 0 ]; then
    export HOME=/root
    mkdir -p /root/steamcmd && cd /root/steamcmd || exit 1
    curl -fsSL --retry 3 --connect-timeout 20 --max-time 300 https://steamcdn-a.akamaihd.net/client/installer/steamcmd_linux.tar.gz | tar xz
    for attempt in 1 2; do
        arguments=()
        for id in "${ids[@]}"; do
            grep -qx "$id" /tmp/loaded || arguments+=(+workshop_download_item 1281930 "$id")
        done
        [ ${#arguments[@]} -eq 0 ] && break
        left=$((deadline - SECONDS))
        [ $left -le 0 ] && break
        # SteamCMD reports success even if a download failed, so only its messages count.
        timeout -k 30 "$left" ./steamcmd.sh +force_install_dir "$stage" +login anonymous "${arguments[@]}" +quit < /dev/null | tee /tmp/steam.log
        grep -aoE 'Success\. Downloaded item [0-9]+' /tmp/steam.log | grep -oE '[0-9]+$' >> /tmp/loaded
    done
fi
cat > /tmp/report.pl <<'PERL'
use strict;
use warnings;
use Digest::SHA;
use MIME::Base64;
my ($nonce, $root, $work, @ids) = @ARGV;
my $content = 'steamapps/workshop/content/1281930';
open(my $out, '>', "$work/report.new") or die;
sub row { print $out join("\t", map { my $v = $_ // ''; $v =~ s/[\t\r\n]/ /g; $v } @_), "\n" }
sub bytes {
    my ($f, $n) = @_;
    die 'length' if $n < 0 || $n > 4194304;
    my $data = '';
    while (length($data) < $n) { read($f, $data, $n - length($data), length($data)) or die 'short' }
    return $data;
}
sub text {
    my $f = shift;
    my ($n, $shift) = (0, 0);
    while (1) {
        my $b = ord(bytes($f, 1));
        $n |= ($b & 127) << $shift;
        last if $b < 128;
        $shift += 7;
        die 'length' if $shift > 28;
    }
    return bytes($f, $n);
}
sub number { return unpack('l<', bytes($_[0], 4)) }
sub updated {
    my ($folder, $id) = @_;
    open(my $f, '<', "$folder/steamapps/workshop/appworkshop_1281930.acf") or return 0;
    local $/;
    my $acf = <$f>;
    return $acf =~ /"$id"\s*\{[^{}]*?"timeupdated"\s*"(\d+)"/ ? $1 : 0;
}
sub mod {
    my ($place, $path, $file, $check) = @_;
    return if -l $file || !-f _;
    my ($size, $time) = (stat(_))[7, 9];
    eval {
        open(my $f, '<:raw', $file) or die;
        die 'format' if bytes($f, 4) ne 'TMOD';
        my $loader = text($f);
        my $hash = bytes($f, 20);
        bytes($f, 256);
        my $length = unpack('L<', bytes($f, 4));
        my $start = tell($f);
        my $good = $length == $size - $start ? 1 : 0;
        if ($good && $check) {
            $good = Digest::SHA->new(1)->addfile($f)->digest eq $hash ? 1 : 0;
            seek($f, $start, 0);
        }
        my ($name, $version, $count) = (text($f), text($f), number($f));
        die 'count' if $count < 0 || $count > 500000;
        my ($offset, $info) = (0, undef);
        for (1 .. $count) {
            my ($entry, $full, $packed) = (text($f), number($f), number($f));
            die 'entry' if $full < 0 || $packed < 0;
            $info = [$offset, $full, $packed] if $entry eq 'Info';
            $offset += $packed;
        }
        die 'info' if !$info;
        seek($f, tell($f) + $info->[0], 0);
        my $data = bytes($f, $info->[2]);
        row('M', $place, $path, $size, $time, $good, $loader, $name, $version, $info->[1], encode_base64($data, ''));
        1;
    } or row('X', $place, $path, $size, $time);
}
sub folder {
    my ($place, $base, $id, $check) = @_;
    my $folder = "$base/$content/$id";
    return if -l $folder || !-d _;
    row('F', $place, $id, (stat(_))[9], updated($base, $id));
    for my $file (glob("$folder/*.tmod"), grep { !-l ($_ =~ s{/[^/]*$}{}r) } glob("$folder/*/*.tmod")) {
        mod($place, substr($file, length("$base/$content/")), $file, $check);
    }
}
row('TMM', $nonce);
if (open(my $f, '<:raw', "$root/tModLoader.dll")) {
    local $/;
    row('V', $1) if <$f> =~ /1\.4\.\d+(?:\.\d+)?\+(\d{4}\.\d+\.\d+\.\d+)\|/;
}
my %loaded = map { chomp; $_ => 1 } do { open(my $f, '<', '/tmp/loaded') or die; <$f> };
row('D', $_, $loaded{$_} ? 1 : 0) for @ids;
folder('stage', "$work/stage", $_, 1) for grep { $loaded{$_} } @ids;
if (opendir(my $d, "$root/$content")) {
    folder('live', $root, $_, 0) for sort grep { /^[1-9][0-9]{0,19}$/ } readdir($d);
}
if (!-l "$root/mods" && opendir(my $d, "$root/mods")) {
    mod('live', "mods/$_", "$root/mods/$_", 0) for sort grep { /\.tmod$/ } readdir($d);
}
row('END');
close($out) or die;
PERL
perl /tmp/report.pl "$nonce" "$root" "$work" "${ids[@]}" || exit 1
chown -hR "$(stat -c %u:%g "$root")" "$work"
mv "$work/report.new" "$work/report"
echo 'Finished'
exit 0
