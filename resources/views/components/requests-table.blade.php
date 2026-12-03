<table class="table table-striped table-hover">
    <thead class="table-dark">
        <tr>
            <th scope="col">#</th>
            <th scope="col">Name</th>
            <th scope="col">Email</th>
            <th scope="col">Actions</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($roleRequests as $user)
            <tr>
                <th scope="row">{{$user->id}}</th>
                <td>{{$user->name}}</td>
                <td>{{$user->email}}</td>
                <td>
                    {{-- CH2 - Cambio ruolo via <form> e non piu' via <a href>.
                         Un link e' una GET: cambiava ruolo con una sola navigazione,
                         quindi era attaccabile in CSRF. Il form manda POST e usa la
                         direttiva method-spoofing di Blade (l'HTML conosce solo
                         GET/POST: Laravel legge il campo nascosto _method e instrada
                         sulla rotta PATCH); la direttiva csrf aggiunge il token nascosto
                         che prova che la richiesta parte davvero dalla nostra pagina. --}}
                    @switch($role)
                        @case('admin')
                            <form action="{{route('admin.setAdmin', $user)}}" method="POST">
                                @csrf
                                @method('PATCH')
                                <button type="submit" class="btn btn-secondary">Enable {{$role}}</button>
                            </form>
                            @break
                        @case('revisor')
                        <form action="{{route('admin.setRevisor', $user)}}" method="POST">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="btn btn-secondary">Enable {{$role}}</button>
                        </form>
                        @break
                        @case('writer')
                        <form action="{{route('admin.setWriter', $user)}}" method="POST">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="btn btn-secondary">Enable {{$role}}</button>
                        </form>
                            @break
                    @endswitch
                </td>
            </tr>
        @endforeach
    </tbody>
</table>
