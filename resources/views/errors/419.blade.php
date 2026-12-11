@extends('errors.layout')
@section('code', '419')
@section('title', 'Page expired')
@section('message', 'The page was open too long and its security check ran out, so nothing was saved. Go back, refresh the page, and try again.')
@section('actions')
    <button type="button" class="btn btn-primary" onclick="history.length > 1 ? history.back() : location.assign(@js(url('/')))">Go back and try again</button>
    <a href="{{ url('/') }}" class="btn btn-secondary">Go to Overview</a>
@endsection
