{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
    <channel>
        <title>{{ $site->name() }} · {{ $site->blog()['title'] ?: 'Blog' }}</title>
        <link>{{ url('/'.$site->blogBase()) }}</link>
        <description>{{ $site->blog()['intro'] ?? '' }}</description>
        <language>{{ $site->lang() }}</language>
        <atom:link href="{{ route('website.feed') }}" rel="self" type="application/rss+xml" />
        @foreach ($posts as $post)
            <item>
                <title>{{ $post->title }}</title>
                <link>{{ url('/'.$site->blogBase().'/'.$post->slug) }}</link>
                <guid isPermaLink="true">{{ url('/'.$site->blogBase().'/'.$post->slug) }}</guid>
                <pubDate>{{ $post->published_at?->toRfc2822String() }}</pubDate>
                @if ($post->category)<category>{{ $post->category }}</category>@endif
                <description>{{ $post->excerpt ?: \Illuminate\Support\Str::limit(trim(strip_tags(\Illuminate\Support\Str::markdown((string) $post->body, ['html_input' => 'escape']))), 300) }}</description>
            </item>
        @endforeach
    </channel>
</rss>
