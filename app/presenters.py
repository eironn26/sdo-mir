def public_user(user):
    return {
        "id": user["id"],
        "email": user["email"],
        "full_name": user["full_name"],
        "role": user["role"],
        "position_id": user["position_id"],
        "position_name": user["position_name"],
        "is_active": bool(user["is_active"]),
        "must_change_password": bool(user["must_change_password"]),
        "has_signature": bool(user["has_signature"]),
    }


def flag_columns(record, columns):
    return {key: (bool(value) if key in columns else value) for key, value in record.items()}
